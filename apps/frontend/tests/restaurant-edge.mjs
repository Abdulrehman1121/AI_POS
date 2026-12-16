import assert from 'node:assert/strict'
import { once } from 'node:events'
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
  assert.equal(orders[0].items[0].note, 'Serve separately')
  console.log('PASS reconnect acknowledged exactly one order with the queued kitchen note')

  await terminal.getByRole('button', { name: 'Kitchen', exact: true }).click()
  const ticket = terminal.locator('article').filter({ hasText: orderNumber })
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
  await invoice.getByRole('button', { name: 'Close', exact: true }).click()
  await orderCard.getByText('completed', { exact: true }).waitFor()
  console.log('PASS kitchen, bill request, equal split, cash, digital verification and receipt availability')

  await terminal.getByRole('button', { name: 'Sales', exact: true }).click()
  await terminal.getByText('Verified payment count', { exact: true }).waitFor()
  const report = await staff.request.get(base + '/api/staff/reports/sales', { headers })
  assert.equal(report.status(), 200, await report.text())
  assert.ok((await report.json()).verified_payments_minor >= orders[0].total_minor)
  await terminal.getByRole('button', { name: 'Stock', exact: true }).click()
  await terminal.getByRole('rowheader', { name: 'Chicken' }).waitFor()
  console.log('PASS branch ledger sales and seeded stock balance are visible')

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
  await terminal.getByText('Register closed and reconciled.', { exact: true }).waitFor()
  const zero = new Intl.NumberFormat('en-PK', { style: 'currency', currency: 'PKR' }).format(0)
  assert.ok((await terminal.getByText(/Last close/).innerText()).endsWith(`Variance ${zero}`))
  await terminal.getByRole('button', { name: 'Tables', exact: true }).click()
  await tableCard.getByRole('button', { name: 'Close session' }).click()
  await tableCard.getByRole('button', { name: 'Finish cleaning' }).click()
  await tableCard.getByText('available', { exact: true }).waitFor()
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
