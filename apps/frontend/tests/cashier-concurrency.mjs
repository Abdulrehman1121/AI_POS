import assert from 'node:assert/strict'
import { randomUUID } from 'node:crypto'

const origin = process.env.TRIFOLD_TEST_URL
const password = process.env.RESTAURANT_DEMO_PASSWORD
if (!origin || !password) throw new Error('Set TRIFOLD_TEST_URL and RESTAURANT_DEMO_PASSWORD for a disposable multi-worker edge.')

let bearer
async function request(path, payload, valid = [200, 201], authorization = bearer) {
  const response = await fetch(new URL(`/api${path}`, origin), {
    method: payload ? 'POST' : 'GET',
    body: payload ? JSON.stringify(payload) : undefined,
    headers: {
      Accept: 'application/json',
      'Content-Type': 'application/json',
      ...(authorization ? { Authorization: `Bearer ${authorization}` } : {}),
    },
    signal: AbortSignal.timeout(20_000),
  })
  assert.ok(valid.includes(response.status), `${path} returned ${response.status}; expected ${valid.join(', ')}`)
  return { status: response.status, data: await response.json() }
}

bearer = (await request('/login', { email: 'owner1@demo.test', password })).data.token
if (process.env.TRIFOLD_TEST_REGISTER_HANDOVER === '1') {
  const { registers, sessions } = (await request('/staff/registers')).data
  assert.ok(registers.length && !sessions.some((session) => session.status === 'open'), 'Start with a fresh demo drawer')
  const registerPath = `/staff/registers/${registers[0].id}/open`
  const password = `fixture-${randomUUID()}`
  const tokens = []
  for (const label of ['First', 'Second']) {
    const email = `handover-${randomUUID()}@demo.test`
    await request('/staff/team', { name: `${label} test cashier`, email, password, role: 'cashier' })
    tokens.push((await request('/login', { email, password })).data.token)
  }
  const opening = { opening_minor: 2000 }
  const race = await Promise.all(tokens.map((token) => request(registerPath, opening, [201, 409], token)))
  assert.deepEqual(race.map(({ status }) => status).sort(), [201, 409])
  const winner = race.findIndex(({ status }) => status === 201)
  const other = 1 - winner
  const winningSession = race[winner].data
  const closePath = `/staff/register-sessions/${winningSession.id}/close`
  await request(closePath, { actual_minor: 2000 }, [404], tokens[other])
  assert.equal((await request(closePath, { actual_minor: 2000 }, [200], tokens[winner])).data.variance_minor, 0)
  const reopened = (await request(registerPath, { opening_minor: 2500 }, [201], tokens[other])).data
  assert.notEqual(reopened.id, winningSession.id)
  assert.equal((await request(`/staff/register-sessions/${reopened.id}/close`, { actual_minor: 2500 }, [200], tokens[other])).data.variance_minor, 0)
  console.log('PASS concurrent drawer opens allow one cashier and the next cashier can take over after an exact close')
}

const menu = (await request('/staff/menu')).data
const product = menu.find((item) => item.name === 'Chicken Biryani')
assert.ok(product)

const submission = {
  lines: [{ product_id: product.id, qty: 1 }],
  idempotency_key: randomUUID(),
}
const orders = await Promise.all(Array.from({ length: 8 }, () => request('/staff/orders', submission)))
assert.equal(new Set(orders.map(({ data }) => data.order.id)).size, 1)
assert.equal(orders.filter(({ data }) => data.replay === false).length, 1)
const orderId = orders[0].data.order.id

const distinct = await Promise.all(Array.from({ length: 6 }, () =>
  request('/staff/orders', { ...submission, idempotency_key: randomUUID() })))
assert.equal(new Set(distinct.map(({ data }) => data.order.id)).size, distinct.length)
assert.ok(distinct.every(({ data }) => !data.replay))

const splits = await Promise.all(Array.from({ length: 4 }, () => request(`/staff/orders/${orderId}/split`, { guests: 2 })))
assert.equal(new Set(splits.map(({ data }) => JSON.stringify(data.map((invoice) => invoice.id)))).size, 1)

let { registers, sessions } = (await request('/staff/registers')).data
let register = sessions.find((session) => session.status === 'open')
if (!register) {
  register = (await request(`/staff/registers/${registers[0].id}/open`, { opening_minor: 0 })).data
}
const [first, second] = splits[0].data
const cash = (invoice) => ({
  method: 'cash', amount_minor: invoice.total_minor, tendered_minor: invoice.total_minor, idempotency_key: randomUUID(),
})

if (process.env.TRIFOLD_EXPECT_LEDGER_FAILURE === '1') {
  await request(`/staff/invoices/${first.id}/pay`, cash(first), [500])
  const rolledBack = (await request(`/staff/invoices/${first.id}`)).data
  assert.equal(rolledBack.paid_minor, 0)
  assert.deepEqual(rolledBack.payments, [])
  assert.equal(rolledBack.status, 'open')
  console.log('PASS database ledger failure leaves the invoice open and records no payment')
} else {
  const details = cash(first)
  const retries = await Promise.all(Array.from({ length: 6 }, () => request(`/staff/invoices/${first.id}/pay`, details)))
  assert.equal(new Set(retries.map(({ data }) => data.id)).size, 1)
  const competing = await Promise.all(Array.from({ length: 4 }, () => request(`/staff/invoices/${second.id}/pay`, cash(second), [200, 422])))
  assert.equal(competing.filter(({ status }) => status === 200).length, 1)
  const recorded = await Promise.all([first, second].map((invoice) => request(`/staff/invoices/${invoice.id}`)))
  for (const { data: invoice } of recorded) {
    assert.equal(invoice.status, 'paid')
    assert.equal(invoice.payments.length, 1)
    assert.equal(invoice.paid_minor, invoice.total_minor)
  }
  console.log('PASS concurrent order, split and payment retries preserve one order, one set of shares and one payment per invoice')
}
