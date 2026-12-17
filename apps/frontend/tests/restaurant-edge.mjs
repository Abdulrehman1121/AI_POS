import assert from 'node:assert/strict'
import { once } from 'node:events'
import { readFile } from 'node:fs/promises'
import { createServer, request as httpRequest } from 'node:http'
import { request as httpsRequest } from 'node:https'
import { chromium } from 'playwright'

const base = (process.env.TRIFOLD_TEST_URL ?? 'http://localhost:3000').replace(/\/$/, '')
const password = process.env.RESTAURANT_DEMO_PASSWORD
if (!password) throw new Error('Set RESTAURANT_DEMO_PASSWORD for a disposable demo installation.')

let edgeAvailable = true
const upstream = new URL(base)
const upstreamRequest = upstream.protocol === 'https:' ? httpsRequest : httpRequest
const guestEdge = createServer((incoming, outgoing) => {
  if (!edgeAvailable) {
    incoming.socket.destroy()
    return
  }
  const target = new URL(incoming.url, upstream)
  const proxy = upstreamRequest(target, {
    method: incoming.method,
    headers: { ...incoming.headers, host: upstream.host },
  }, (response) => {
    outgoing.writeHead(response.statusCode, response.headers)
    response.pipe(outgoing)
  })
  proxy.on('error', () => outgoing.destroy())
  incoming.pipe(proxy)
})
guestEdge.listen(0, '127.0.0.1')
await once(guestEdge, 'listening')
const guestOrigin = `http://127.0.0.1:${guestEdge.address().port}`

const browser = await chromium.launch({
  ...(process.env.TRIFOLD_CHROMIUM ? { executablePath: process.env.TRIFOLD_CHROMIUM } : {}),
})
try {
  const staff = await browser.newContext()
  const login = await staff.request.post(base + '/api/login', {
    data: { email: 'owner1@demo.test', password },
  })
  assert.equal(login.status(), 200, await login.text())
  const headers = { Authorization: `Bearer ${(await login.json()).token}` }
  const response = await staff.request.get(base + '/api/staff/tables', { headers })
  const table = (await response.json()).find((entry) => entry.occupancy === 'available')
  assert.ok(table, 'A demo table must be available')

  const terminal = await staff.newPage()
  await terminal.goto(base)
  await terminal.getByLabel('Email').fill('owner1@demo.test')
  await terminal.getByLabel('Password').fill(password)
  await terminal.getByRole('button', { name: 'Continue' }).click()
  await terminal.getByRole('button', { name: 'Edit menu', exact: true }).click()
  await terminal.getByText('Add a kitchen station to this branch', { exact: true }).click()
  await terminal.getByLabel('Station name').fill('Grill line')
  await terminal.getByLabel('Station code').fill('GRILL-DEMO')
  await terminal.getByRole('button', { name: 'Add station', exact: true }).click()
  await terminal.getByText('Kitchen station added.', { exact: true }).waitFor()
  await terminal.getByLabel('Dish', { exact: true }).selectOption({ label: 'Chicken Karahi' })
  await terminal.getByRole('group', { name: 'Urdu', exact: true }).getByLabel('Dish name').fill('چکن کڑاہی')
  await terminal.getByLabel('Dish kitchen station').selectOption({ label: 'Grill line' })
  await terminal.getByRole('button', { name: 'Save menu changes' }).click()
  await terminal.getByText('Menu changes saved.', { exact: true }).waitFor()
  await terminal.getByRole('button', { name: 'Printers', exact: true }).click()
  const printerName = 'Receipt test printer'
  if (!await terminal.getByText(`${printerName} · Active`, { exact: true }).count()) {
    await terminal.getByLabel('Printer name').fill(printerName)
    await terminal.getByLabel('Printer LAN IPv4 address').fill('192.168.250.247')
    await terminal.getByRole('button', { name: 'Add printer' }).click()
  }
  await terminal.getByText(`${printerName} · Active`, { exact: true }).waitFor()
  await terminal.getByRole('button', { name: 'Tables', exact: true }).click()
  const tableCard = terminal.locator('article').filter({ has: terminal.getByRole('heading', { name: table.name, exact: true }) })
  await tableCard.getByRole('button', { name: 'Show QR' }).click()
  await terminal.getByRole('link', { name: 'Download QR code' }).waitFor()
  await terminal.getByRole('button', { name: 'Close', exact: true }).click()
  await tableCard.getByLabel(`Guests for ${table.name}`).fill('5')
  await tableCard.getByRole('button', { name: 'Open table' }).click()
  const pinLabel = tableCard.locator('.table-pin strong')
  await pinLabel.waitFor()
  const pin = await pinLabel.innerText()

  const guest = await browser.newContext({ viewport: { width: 390, height: 844 } })
  const page = await guest.newPage()
  const external = []
  page.on('request', (request) => {
    if (request.url().startsWith('http') && new URL(request.url()).origin !== guestOrigin) external.push(request.url())
  })
  await guest.route((url) => url.origin !== guestOrigin, (route) => route.abort())
  page.on('pageerror', (error) => console.error('Guest browser error', error.message))
  page.on('requestfailed', (request) => {
    if (request.resourceType() === 'script') console.error('Guest script failed', new URL(request.url()).pathname, request.failure())
  })
  await page.goto(guestOrigin + '/?table=' + table.public_id)
  await page.getByRole('button', { name: 'Add Chicken Karahi', exact: true }).waitFor()
  await page.getByLabel('Menu language').selectOption('ur')
  await page.getByRole('heading', { name: 'چکن کڑاہی', exact: true }).waitFor()
  await page.getByLabel('Menu language').selectOption('en')
  await page.getByLabel('Table PIN').fill(pin)
  await page.getByRole('button', { name: 'Join table' }).click()
  await page.getByRole('button', { name: 'Leave table' }).waitFor()
  await page.waitForFunction(() => Boolean(navigator.serviceWorker.controller))
  assert.deepEqual(external, [])
  assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), true)
  console.log('PASS first-visit mobile browser loads and joins with only the edge origin allowed')

  edgeAvailable = false
  await page.evaluate(() => window.dispatchEvent(new Event('offline')))
  await page.getByRole('button', { name: 'Use suggested meal' }).click()
  await page.getByText('Suggested meal added to cart').waitFor()
  const offlineNavigation = await page.reload({ waitUntil: 'domcontentloaded' })
  assert.equal(offlineNavigation.fromServiceWorker(), true)
  await page.getByRole('button', { name: 'Queue order' }).waitFor()
  await page.getByRole('button', { name: 'Add Chicken Karahi', exact: true }).click()
  const variation = page.getByLabel('Variation for Chicken Karahi')
  const largeId = await variation.locator('option').filter({ hasText: 'Large' }).getAttribute('value')
  assert.ok(largeId)
  await variation.selectOption(largeId)
  await page.getByLabel('Extra naan', { exact: false }).click()
  await page.locator('label').filter({ hasText: 'Extra naan' }).locator('input:checked').waitFor()
  const note = page.getByRole('textbox', { name: /Kitchen note/ }).first()
  await note.fill('Serve separately')
  await page.getByRole('button', { name: 'Queue order' }).click()
  await page.getByText('Awaiting restaurant confirmation').waitFor()
  await page.reload({ waitUntil: 'domcontentloaded' })
  await page.getByText('Awaiting restaurant confirmation').waitFor()
  const before = await staff.request.get(base + '/api/staff/orders', { headers })
  assert.equal((await before.json()).filter((order) => order.dining_table_id === table.id && order.status === 'confirmed').length, 0)
  console.log('PASS offline shell, menu, cart and pending order survive reloads with no confirmed order')

  edgeAvailable = true
  await page.evaluate(() => window.dispatchEvent(new Event('online')))
  await page.getByRole('heading', { name: 'Order tracking' }).waitFor()
  const orderNumber = await page.locator('.guest-orders article small').first().innerText()
  const after = await staff.request.get(base + '/api/staff/orders', { headers })
  const orders = (await after.json()).filter((order) => order.dining_table_id === table.id && order.status === 'confirmed')
  assert.equal(orders.length, 1)
  assert.equal(orders[0].number, orderNumber)
  assert.ok(orders[0].items.some((item) => item.note === 'Serve separately'))
  const customized = orders[0].items.find((item) => item.name_snapshot === 'Chicken Karahi · Large')
  assert.ok(customized?.modifiers.some((modifier) => modifier.name_snapshot === 'Extra naan'))
  console.log('PASS reconnect acknowledged exactly one order with the queued kitchen note')

  await terminal.getByRole('button', { name: 'Kitchen', exact: true }).click()
  await terminal.getByLabel('Kitchen station').selectOption({ label: 'Grill line' })
  const ticket = terminal.locator('article').filter({ hasText: orderNumber })
  await ticket.getByText('Chicken Karahi · Large', { exact: false }).waitFor()
  assert.equal(await ticket.getByText('Chicken Biryani', { exact: false }).count(), 0)
  await terminal.getByLabel('Kitchen station').selectOption('')
  await ticket.getByText('pending', { exact: true }).first().waitFor()
  for (const name of ['Start', 'Mark ready', 'Mark served']) {
    const controls = ticket.getByRole('button', { name, exact: true })
    while (await controls.count()) {
      const count = await controls.count()
      await controls.first().click()
      await terminal.waitForFunction(({ number, label, previous }) => {
        const card = [...document.querySelectorAll('article')].find((candidate) => candidate.textContent.includes(number))
        return [...(card?.querySelectorAll('button') ?? [])].filter((button) => button.textContent.trim() === label).length < previous
      }, { number: orderNumber, label: name, previous: count })
    }
  }
  await ticket.getByText('served', { exact: true }).first().waitFor()

  await page.getByRole('button', { name: 'Request bill' }).click()
  await page.getByText('Request received', { exact: true }).waitFor()
  await terminal.getByRole('button', { name: 'Notifications', exact: true }).click()
  const alerts = terminal.locator('article').filter({ hasText: `Bill requested · ${table.name}` })
  const latestAlert = alerts.first()
  await latestAlert.getByRole('button', { name: 'Acknowledge for branch' }).click()
  await latestAlert.getByText('Acknowledged for branch', { exact: true }).waitFor()
  console.log('PASS kitchen station filter and branch notification acknowledgement')
  await terminal.getByRole('button', { name: 'Service', exact: true }).click()
  const bill = terminal.locator('article').filter({
    has: terminal.getByRole('heading', { name: 'bill', exact: true }),
  }).filter({ hasText: table.name })
  await bill.getByRole('button', { name: 'Complete' }).click()
  await terminal.getByText('Request completed.', { exact: true }).waitFor()

  await terminal.getByRole('button', { name: 'Registers', exact: true }).click()
  await terminal.getByLabel('Opening float').fill('1000')
  await terminal.getByRole('button', { name: 'Open register' }).click()
  await terminal.getByText('Register opened.', { exact: true }).waitFor()
  await terminal.getByRole('button', { name: 'Orders', exact: true }).click()
  const orderCard = terminal.locator('article').filter({ hasText: orderNumber })
  await orderCard.getByRole('button', { name: 'Split equally' }).click()
  await orderCard.getByRole('button', { name: 'Guest 1 · open' }).click()
  const invoice = terminal.getByRole('dialog', { name: 'Invoice' })
  const amount = await invoice.getByLabel('Amount').inputValue()
  await invoice.getByLabel('Cash received').fill(amount)
  await invoice.getByRole('button', { name: 'Record payment' }).click()
  await invoice.getByRole('button', { name: 'Print receipt' }).waitFor()
  await invoice.getByLabel('Receipt printer').selectOption({ label: printerName })
  await invoice.getByRole('button', { name: 'Queue receipt' }).click()
  await invoice.getByText(/Receipt job .* queued/).waitFor()
  const firstJob = await invoice.getByText(/Receipt job .* queued/).innerText()
  await invoice.getByRole('button', { name: 'Queue receipt' }).click()
  await invoice.getByText(firstJob, { exact: true }).waitFor()
  console.log('PASS a retried receipt submission returns the existing print job')
  const receipt = await terminal.pdf({ format: 'A5' })
  assert.equal(receipt.subarray(0, 5).toString(), '%PDF-')
  assert.ok(receipt.length > 1000)
  await invoice.getByRole('button', { name: 'Close', exact: true }).click()

  await orderCard.getByRole('button', { name: 'Guest 2 · open' }).click()
  await invoice.getByLabel('Payment method').selectOption('raast')
  await invoice.getByLabel('Provider reference').fill('DEMO-RAAST-TEST')
  await invoice.getByRole('button', { name: 'Record payment' }).click()
  terminal.once('dialog', (dialog) => dialog.accept())
  await invoice.getByRole('button', { name: 'Verify payment' }).click()
  await invoice.getByRole('button', { name: 'Print receipt' }).waitFor()
  await invoice.getByRole('button', { name: 'Record refund' }).click()
  await invoice.getByLabel('Refund amount').fill('0.01')
  await invoice.getByLabel('Refund reason').fill('Demo payment correction')
  await invoice.getByRole('button', { name: 'Confirm refund' }).click()
  await invoice.getByText('Refund recorded.', { exact: true }).waitFor()
  await invoice.getByRole('button', { name: 'Close', exact: true }).click()
  await orderCard.getByText('completed', { exact: true }).waitFor()
  console.log('PASS kitchen, bill request, equal split, cash, digital verification and receipt availability')

  await terminal.getByRole('button', { name: 'Sales', exact: true }).click()
  await terminal.getByText('Verified payment count', { exact: true }).waitFor()
  await terminal.getByRole('button', { name: 'Summarize business day' }).click()
  await terminal.getByText(/recorded .* in net sales across/).waitFor()
  const report = await staff.request.get(base + '/api/staff/reports/sales', { headers })
  assert.equal(report.status(), 200, await report.text())
  const sales = await report.json()
  assert.ok(sales.verified_payments_minor >= orders[0].total_minor)
  const ledgerDownload = terminal.waitForEvent('download')
  await terminal.getByRole('button', { name: 'Download ledger CSV' }).click()
  const ledger = await ledgerDownload
  assert.equal(ledger.suggestedFilename(), `branch-ledger-${sales.date}.csv`)
  const csv = await readFile(await ledger.path(), 'utf8')
  assert.match(csv, /^entry_id,posted_at,invoice_id,payment_id,/)
  assert.match(csv, /,revenue,(credit|debit),\d+/)
  await terminal.getByRole('button', { name: 'Stock', exact: true }).click()
  await terminal.getByRole('rowheader', { name: 'Chicken' }).waitFor()
  console.log('PASS branch ledger sales and seeded stock balance are visible')

  const beforeStock = await staff.request.get(base + '/api/staff/inventory/balances', { headers })
  const chicken = (await beforeStock.json()).find((row) => row.ingredient === 'Chicken')
  const supplier = `Demo supplier ${Date.now()}`
  await terminal.getByRole('button', { name: 'Purchases', exact: true }).click()
  await terminal.getByLabel('New supplier').fill(supplier)
  await terminal.getByRole('button', { name: 'Add supplier' }).click()
  await terminal.getByText('Supplier saved.', { exact: true }).waitFor()
  await terminal.getByLabel('Purchase supplier').selectOption({ label: supplier })
  await terminal.getByLabel('Ingredient for line 1').selectOption({ label: 'Chicken' })
  await terminal.getByLabel('Quantity in base units').fill('10')
  await terminal.getByLabel('Cost in minor units per base unit').fill('80')
  await terminal.getByRole('button', { name: 'Create purchase' }).click()
  const purchase = terminal.locator('article').filter({ hasText: supplier })
  await purchase.getByRole('button', { name: 'Approve purchase' }).click()
  await purchase.getByLabel('Stock location').selectOption({ label: chicken.location })
  await purchase.getByRole('button', { name: 'Receive purchase' }).click()
  await terminal.getByText('Stock received.', { exact: true }).waitFor()
  const afterStock = await staff.request.get(base + '/api/staff/inventory/balances', { headers })
  assert.equal(Number((await afterStock.json()).find((row) => row.id === chicken.id).quantity_base), Number(chicken.quantity_base) + 10)
  console.log('PASS purchase approval and receiving increase the branch stock balance')

  await page.getByLabel('Comments').fill('Browser test feedback')
  await page.getByRole('button', { name: 'Send feedback' }).click()
  await page.getByText('The restaurant received your feedback').waitFor()
  await terminal.getByRole('button', { name: 'Feedback', exact: true }).click()
  await terminal.getByText('Browser test feedback', { exact: true }).first().waitFor()

  await terminal.getByRole('button', { name: 'Tables', exact: true }).click()
  await tableCard.getByRole('button', { name: 'Close session' }).click()
  await tableCard.getByRole('button', { name: 'Finish cleaning' }).click()
  await tableCard.getByText('available', { exact: true }).waitFor()
  await terminal.getByRole('button', { name: 'Waiting list', exact: true }).click()
  const partyName = `Demo party ${Date.now()}`
  await terminal.getByLabel('Party name').fill(partyName)
  await terminal.getByRole('button', { name: 'Add party' }).click()
  await terminal.getByLabel(`Table for ${partyName}`).selectOption(String(table.id))
  await terminal.locator('article').filter({ hasText: partyName }).getByRole('button', { name: 'Seat party' }).click()
  await terminal.getByText(`${partyName} seated`, { exact: false }).waitFor()

  await terminal.getByRole('button', { name: 'Registers', exact: true }).click()
  await terminal.getByLabel('Cash counted').fill((1000 + Number(amount)).toFixed(2))
  await terminal.getByRole('button', { name: 'Close register' }).click()
  await terminal.getByText('Register closed.', { exact: true }).waitFor()
  const zero = new Intl.NumberFormat('en-PK', { style: 'currency', currency: 'PKR' }).format(0)
  assert.ok((await terminal.getByText(/Last close/).innerText()).endsWith(`Variance ${zero}`))
  await terminal.getByRole('button', { name: 'Tables', exact: true }).click()
  await tableCard.getByRole('button', { name: 'Close session' }).click()
  await tableCard.getByRole('button', { name: 'Finish cleaning' }).click()
  await tableCard.getByText('available', { exact: true }).waitFor()
  await terminal.getByRole('button', { name: 'Team', exact: true }).click()
  const staffName = `Test cashier ${Date.now()}`
  await terminal.getByLabel('Name', { exact: true }).fill(staffName)
  const staffEmail = `cashier-${Date.now()}@demo.test`
  await terminal.getByLabel('Email', { exact: true }).fill(staffEmail)
  await terminal.getByLabel('Staff role').selectOption('cashier')
  await terminal.getByLabel('Initial password').fill('browser-test-password-2026')
  await terminal.getByRole('button', { name: 'Create account' }).click()
  const member = terminal.locator('article').filter({ hasText: staffName })
  await member.getByText(staffEmail).waitFor()

  const cashierContext = await browser.newContext()
  const cashier = await cashierContext.newPage()
  await cashier.goto(base)
  await cashier.getByLabel('Email', { exact: true }).fill(staffEmail)
  await cashier.getByLabel('Password', { exact: true }).fill('browser-test-password-2026')
  await cashier.getByRole('button', { name: 'Continue', exact: true }).click()
  await cashier.getByRole('button', { name: 'Registers', exact: true }).click()
  await cashier.getByLabel(/Opening float/).fill('100')
  await cashier.getByRole('button', { name: 'Open register' }).click()
  await cashier.getByLabel(/Adjustment amount/).fill('25')
  await cashier.getByLabel('Adjustment reason').fill('Added change')
  await cashier.getByRole('button', { name: 'Record cash adjustment' }).click()
  await cashier.getByText('Cash adjustment recorded.', { exact: true }).waitFor()
  await cashier.getByLabel(/Cash counted/).fill('120')
  const closingNote = `Counted drawer ${Date.now()}`
  await cashier.getByLabel('Closing note').fill(closingNote)
  await cashier.getByRole('button', { name: 'Close register' }).click()
  await cashier.getByText('Variance awaiting approval').waitFor()
  await terminal.getByRole('button', { name: 'Registers', exact: true }).click()
  const varianceCard = terminal.locator('article').filter({ hasText: closingNote })
  await varianceCard.getByLabel('Review note').fill('Count independently checked')
  await varianceCard.getByRole('button', { name: 'Approve variance' }).click()
  await terminal.getByText('Register variance approved.', { exact: true }).waitFor()
  await cashier.getByText('Variance approved', { exact: true }).waitFor()
  await cashierContext.close()
  await terminal.getByRole('button', { name: 'Team', exact: true }).click()
  console.log('PASS a cashier records a drawer adjustment and a separate manager approves the variance')
  terminal.once('dialog', (dialog) => dialog.accept())
  await member.getByRole('button', { name: 'Revoke access' }).click()
  await member.getByText('Inactive', { exact: true }).waitFor()
  console.log('PASS branch staff provisioning and revocation are visible')

  await terminal.getByRole('button', { name: 'Floor plan', exact: true }).click()
  await terminal.getByLabel('Table to edit').selectOption(String(table.id))
  await terminal.getByLabel('Horizontal position').fill('220')
  await terminal.getByRole('button', { name: 'Save table' }).click()
  await terminal.getByText('Table saved.', { exact: true }).waitFor()
  await terminal.getByRole('button', { name: 'Reservations', exact: true }).click()
  const reservation = `Test reservation ${Date.now()}`
  const restaurantDate = (minutes) => {
    const parts = Object.fromEntries(new Intl.DateTimeFormat('en-GB', {
      timeZone: 'Asia/Karachi', year: 'numeric', month: '2-digit', day: '2-digit',
      hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
    }).formatToParts(Date.now() + minutes * 60_000).map(({ type, value }) => [type, value]))
    return `${parts.year}-${parts.month}-${parts.day}T${parts.hour}:${parts.minute}`
  }
  await terminal.getByLabel('Guest name', { exact: true }).fill(reservation)
  await terminal.getByLabel('Reservation table').selectOption(String(table.id))
  await terminal.getByLabel('Start time').fill(restaurantDate(-5))
  await terminal.getByLabel('End time').fill(restaurantDate(40))
  await terminal.getByRole('button', { name: 'Book table' }).click()
  await terminal.locator('article').filter({ hasText: reservation }).getByRole('button', { name: 'Seat reservation' }).click()
  await terminal.getByText('Reservation seated', { exact: false }).waitFor()
  await terminal.getByRole('button', { name: 'Tables', exact: true }).click()
  await tableCard.getByRole('button', { name: 'Close session' }).click()
  await tableCard.getByRole('button', { name: 'Finish cleaning' }).click()
  await tableCard.getByText('available', { exact: true }).waitFor()
  console.log('PASS floor editing, reservations and table-session seating use the same records')

  await terminal.getByRole('button', { name: 'Customers', exact: true }).click()
  const customer = `Demo customer ${Date.now()}`
  await terminal.getByLabel('Customer name').fill(customer)
  await terminal.getByRole('button', { name: 'Save customer' }).click()
  const customerCard = terminal.locator('article').filter({ hasText: customer })
  await customerCard.getByLabel('Points to add or subtract').fill('25')
  await customerCard.getByLabel('Adjustment reason').fill('Demo loyalty credit')
  await customerCard.getByRole('button', { name: 'Adjust points' }).click()
  await customerCard.getByText('25 points', { exact: true }).waitFor()
  terminal.once('dialog', (dialog) => dialog.accept())
  await customerCard.getByRole('button', { name: 'Record consent' }).click()
  await customerCard.getByText('Marketing consent granted').waitFor()

  await terminal.getByRole('button', { name: 'Expenses', exact: true }).click()
  const expense = `Demo expense ${Date.now()}`
  await terminal.getByLabel('Description', { exact: true }).fill(expense)
  await terminal.getByLabel('Expense category').fill('Cleaning supplies')
  await terminal.getByLabel('Expense date').fill(restaurantDate(0).slice(0, 10))
  await terminal.getByLabel('Expense amount').fill('50')
  await terminal.getByRole('button', { name: 'Draft expense' }).click()
  await terminal.locator('article').filter({ hasText: expense }).getByRole('button', { name: 'Approve expense' }).click()
  await terminal.getByText('Expense approved.', { exact: true }).waitFor()

  await terminal.getByRole('button', { name: 'Promotions', exact: true }).click()
  const coupon = `DEMO-${Date.now()}`
  await terminal.getByLabel('Coupon name').fill('Demo discount')
  await terminal.getByLabel('Coupon code').fill(coupon)
  await terminal.getByLabel('Percentage off').fill('10')
  await terminal.getByLabel('Usage limit').fill('1')
  await terminal.getByRole('button', { name: 'Save coupon' }).click()
  await terminal.getByText('Coupon saved.', { exact: true }).waitFor()
  await terminal.getByRole('button', { name: 'POS', exact: true }).click()
  const dish = terminal.locator('article').filter({ has: terminal.getByRole('heading', { name: 'Chicken Biryani', exact: true }) })
  await dish.getByRole('button', { name: 'Add dish' }).click()
  await terminal.getByLabel('Coupon code').fill(coupon)
  await terminal.getByRole('button', { name: 'Submit order' }).click()
  await terminal.getByText(/Order received/).waitFor()
  const discounted = await staff.request.get(base + '/api/staff/orders', { headers })
  assert.ok((await discounted.json()).some((order) => order.coupon_code === coupon && order.discount_minor > 0))
  console.log('PASS customer consent and loyalty, expense approval and a branch coupon through counter checkout')

  await terminal.getByLabel('Order channel').selectOption('pickup')
  const pickupContact = `Pickup customer ${Date.now()}`
  await terminal.getByLabel('Order contact name').fill(pickupContact)
  await dish.getByRole('button', { name: 'Add dish' }).click()
  await terminal.getByRole('button', { name: 'Submit order' }).click()
  const pickupNotice = terminal.getByText(/Order received.*Pickup code/)
  await pickupNotice.waitFor()
  const [, pickupNumber, pickupCode] = (await pickupNotice.innerText()).match(/Order received · (\S+) · Pickup code (\S+)/)
  await terminal.getByRole('button', { name: 'Kitchen', exact: true }).click()
  const pickupTicket = terminal.locator('article').filter({ hasText: pickupNumber })
  await pickupTicket.getByRole('button', { name: 'Start', exact: true }).click()
  await pickupTicket.getByRole('button', { name: 'Mark ready', exact: true }).click()
  await terminal.getByRole('button', { name: 'Dispatch', exact: true }).click()
  const pickupCard = terminal.locator('article').filter({ hasText: pickupContact })
  await pickupCard.getByLabel('Customer pickup code').fill('INVALID')
  await pickupCard.getByRole('button', { name: 'Confirm handover' }).click()
  await terminal.getByText('Verify the customer’s pickup code.').waitFor()
  await pickupCard.getByLabel('Customer pickup code').fill(pickupCode)
  await pickupCard.getByRole('button', { name: 'Confirm handover' }).click()
  await pickupCard.getByText('pickup · served', { exact: true }).waitFor()
  console.log('PASS staff pickup uses the kitchen workflow and verifies the handover code')

  console.log('PASS internal feedback, cleaning, waitlist seating and zero-variance cash reconciliation')
} catch (error) {
  for (const context of browser.contexts()) {
    for (const page of context.pages()) console.error((await page.locator('body').innerText()).slice(0, 2200))
  }
  throw error
} finally {
  await browser.close()
  guestEdge.close()
}
