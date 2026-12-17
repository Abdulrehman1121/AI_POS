import { useCallback, useEffect, useState, type FormEvent } from 'react'
import { api, ApiError, downloadFile, errorMessage, money } from './api'
import CustomerHistory from './CustomerHistory'

type Customer = { id: number; name: string; email: string | null; phone: string | null; points: number; marketing_consent: boolean | null }
type Expense = { id: number; description: string; spent_on: string; amount_minor: number; status: string }
type Promotion = { id: number; name: string; code: string; value: number; used_count: number; usage_limit: number | null; is_active: boolean }
type Page = 'Customers' | 'Expenses' | 'Promotions'
const resources = { Customers: '/staff/customers', Expenses: '/staff/expenses', Promotions: '/staff/promotions' }

function minor(value: FormDataEntryValue | null) {
  const [whole, fraction = ''] = String(value ?? '').split('.')
  return Number(whole) * 100 + Number(fraction.padEnd(2, '0'))
}

export default function CommercialWorkspace({ page, token, currency, canDraftExpense, canDecideExpense, canExportCustomer }: {
  page: Page; token: string; currency: string; canDraftExpense: boolean; canDecideExpense: boolean; canExportCustomer: boolean
}) {
  const endpoint = resources[page]
  const [rows, setRows] = useState<(Customer | Expense | Promotion)[]>()
  const [notice, setNotice] = useState('')
  const [busy, setBusy] = useState(false)
  const [attempt, setAttempt] = useState<{ path: string; payload: object }>()
  const refresh = useCallback(async () => {
    setRows(await api<(Customer | Expense | Promotion)[]>(endpoint, token, undefined, AbortSignal.timeout(8000)))
  }, [endpoint, token])
  useEffect(() => {
    void Promise.resolve().then(refresh).catch((error: unknown) => setNotice(errorMessage(error)))
  }, [refresh])

  async function write(path: string, payload: object, success: string, form?: HTMLFormElement, retry = false) {
    setNotice('')
    setBusy(true)
    const submission = attempt ?? { path, payload }
    if (retry) setAttempt(submission)
    try {
      await api(submission.path, token, submission.payload, AbortSignal.timeout(8000))
      setAttempt(undefined)
      form?.reset()
      await refresh()
      setNotice(success)
    } catch (error) {
      if (error instanceof ApiError && [401, 403, 404, 409, 422].includes(error.status)) setAttempt(undefined)
      setNotice(errorMessage(error))
    } finally { setBusy(false) }
  }

  function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    const form = event.currentTarget
    const fields = new FormData(form)
    if (page === 'Customers') {
      void write(endpoint, { name: fields.get('name'), email: fields.get('email'), phone: fields.get('phone'), idempotency_key: crypto.randomUUID() },
        'Customer saved.', form, true)
    } else if (page === 'Expenses') {
      void write(endpoint, { description: fields.get('description'), category: fields.get('category'), spent_on: fields.get('spent_on'),
        amount_minor: minor(fields.get('amount')), idempotency_key: crypto.randomUUID() }, 'Expense drafted.', form, true)
    } else {
      void write(endpoint, { name: fields.get('name'), code: fields.get('code'), percent: Number(fields.get('percent')),
        usage_limit: Number(fields.get('limit')) || null }, 'Coupon saved.', form, true)
    }
  }

  return <section>
    {notice && <p className="notice" role="status">{notice}</p>}
    {(page !== 'Expenses' || canDraftExpense) && <form className="panel" onSubmit={submit}>
      <fieldset disabled={!!attempt}>
        <legend>{page === 'Customers' ? 'New customer' : page === 'Expenses' ? 'New expense' : 'New branch coupon'}</legend>
        {page === 'Customers' && <>
          <label>Customer name<input name="name" required maxLength={120} /></label>
          <label>Email<input name="email" type="email" maxLength={255} /></label>
          <label>Phone<input name="phone" type="tel" maxLength={32} /></label>
        </>}
        {page === 'Expenses' && <>
          <label>Description<input name="description" required maxLength={255} /></label>
          <label>Expense category<input name="category" required maxLength={100} /></label>
          <label>Expense date<input name="spent_on" type="date" required /></label>
          <label>Expense amount ({currency})<input name="amount" type="number" step="0.01" min="0.01" max="999999.99" required /></label>
        </>}
        {page === 'Promotions' && <>
          <label>Coupon name<input name="name" required maxLength={120} /></label>
          <label>Coupon code<input name="code" required maxLength={32} /></label>
          <label>Percentage off<input name="percent" type="number" min={1} max={100} required /></label>
          <label>Usage limit<input name="limit" type="number" min={1} max={100000} /></label>
        </>}
      </fieldset>
      <button className="primary" disabled={busy || (!!attempt && attempt.path !== endpoint)}>
        {attempt?.path === endpoint ? 'Retry save' : page === 'Customers' ? 'Save customer' : page === 'Expenses' ? 'Draft expense' : 'Save coupon'}
      </button>
    </form>}
    {rows?.length === 0 && <p>No records yet.</p>}
    <div className="staff-cards">{rows?.map((row) => <article key={row.id}>
      {'points' in row && <>
        <h2>{row.name}</h2>
        <p>{[row.email, row.phone].filter(Boolean).join(' · ')}</p>
        <p>{row.points} points</p>
        <CustomerHistory id={row.id} token={token} currency={currency} />
        <p>Marketing consent {row.marketing_consent === null ? 'unrecorded' : row.marketing_consent ? 'granted' : 'withdrawn'}</p>
        <button disabled={busy || !!attempt} onClick={() => {
          const granted = !row.marketing_consent
          if (granted && !window.confirm('Record that this customer agreed to receive marketing?')) return
          void write(`${endpoint}/${row.id}/consent`, { granted }, 'Consent recorded.')
        }}>{row.marketing_consent ? 'Withdraw consent' : 'Record consent'}</button>
        {canExportCustomer && <button type="button" disabled={busy || !!attempt} onClick={() => {
          setNotice('')
          setBusy(true)
          void downloadFile(`${endpoint}/${row.id}/export`, token, `customer-${row.id}.json`, AbortSignal.timeout(30000))
            .then(() => setNotice('Customer export downloaded.')).catch((error: unknown) => setNotice(errorMessage(error)))
            .finally(() => setBusy(false))
        }}>Download customer data</button>}
        <form onSubmit={(event) => {
          event.preventDefault()
          const form = event.currentTarget
          const fields = new FormData(form)
          void write(`${endpoint}/${row.id}/loyalty`, { points: Number(fields.get('points')),
            reason: fields.get('reason'), idempotency_key: crypto.randomUUID() }, 'Points adjusted.', form, true)
        }}>
          <fieldset disabled={!!attempt}>
            <legend>Manual points adjustment</legend>
            <label>Points to add or subtract<input name="points" type="number" min={-100000} max={100000} required /></label>
            <label>Adjustment reason<input name="reason" maxLength={255} required /></label>
          </fieldset>
          <button disabled={busy || (!!attempt && attempt.path !== `${endpoint}/${row.id}/loyalty`)}>
            {attempt?.path === `${endpoint}/${row.id}/loyalty` ? 'Retry adjustment' : 'Adjust points'}
          </button>
        </form>
      </>}
      {'amount_minor' in row && <>
        <h2>{row.description}</h2><p>{row.spent_on.slice(0, 10)} · {money(row.amount_minor, currency)} · {row.status}</p>
        {canDecideExpense && row.status === 'draft' && <div className="staff-actions">
          <button disabled={busy || !!attempt} onClick={() => void write(`${endpoint}/${row.id}/decision`, { status: 'approved' }, 'Expense approved.')}>Approve expense</button>
          <button disabled={busy || !!attempt} onClick={() => void write(`${endpoint}/${row.id}/decision`, { status: 'rejected' }, 'Expense rejected.')}>Reject expense</button>
        </div>}
      </>}
      {'code' in row && <>
        <h2>{row.name}</h2><p>{row.code} · {row.value / 100}% off · {row.used_count}{row.usage_limit === null ? '' : ` / ${row.usage_limit}`} uses</p>
        <p>{row.is_active ? 'Active' : 'Disabled'}</p>
        <button disabled={busy || !!attempt} onClick={() => void write(`${endpoint}/${row.id}/availability`, { active: !row.is_active }, 'Coupon updated.')}>
          {row.is_active ? 'Disable coupon' : 'Enable coupon'}
        </button>
      </>}
    </article>)}</div>
  </section>
}
