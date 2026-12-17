import { useEffect, useRef, useState } from 'react'
import { api, ApiError, errorMessage, money } from './api'

type Payment = {
  id: number
  method: string
  status: string
  amount_minor: number
  change_minor: number
  refunded_minor?: number | null
  reference: string | null
}

export type Invoice = {
  id: number
  number: string
  status: string
  party_label: string
  total_minor: number
  paid_minor: number
  finalized_at: string | null
  lines?: { id: number; qty: number; description: string; line_total_minor: number }[]
  payments?: Payment[]
}

type RegisterSession = {
  id: number; cash_register_id: number; status: string; opening_minor: number;
  expected_minor: number | null; actual_minor: number | null; variance_minor: number | null
  variance_reviewed_at: string | null
}

type RegisterReview = Pick<RegisterSession, 'id' | 'cash_register_id' | 'expected_minor' | 'actual_minor' | 'variance_minor'>
  & { notes: string | null; closed_at: string }

export type RegisterData = {
  registers: { id: number; name: string }[]
  sessions: RegisterSession[]
  reviews: RegisterReview[]
}

function minor(raw: FormDataEntryValue | null) {
  const value = String(raw ?? '').trim()
  if (!/^\d{1,6}(\.\d{1,2})?$/.test(value)) throw new Error('Enter a valid amount with up to two decimal places.')
  const [whole, fraction = ''] = value.split('.')
  return Number(whole) * 100 + Number(fraction.padEnd(2, '0'))
}

export function RegistersPanel({ data, token, currency, disabled, run, canRecord }: {
  data: RegisterData; token: string; currency: string; disabled: boolean; canRecord: boolean
  run: (action: () => Promise<void>, message?: string) => Promise<void>
}) {
  const adjustment = useRef<{ session: number; amount: number; reason: string; key: string } | undefined>(undefined)
  const reconciliation = (session: Pick<RegisterSession, 'expected_minor' | 'actual_minor' | 'variance_minor'>) =>
    `Expected ${money(session.expected_minor ?? 0, currency)} · Counted ${money(session.actual_minor ?? 0, currency)} · Variance ${money(session.variance_minor ?? 0, currency)}`

  return <>
    {canRecord && <div className="staff-cards">{data.registers.map((register) => {
      const sessions = data.sessions.filter((session) => session.cash_register_id === register.id)
      const current = sessions.find((session) => session.status === 'open')
      const latest = sessions.find((session) => session.status === 'closed')
      return <article key={register.id}><h2>{register.name}</h2>
        {current && <p>Opening float {money(current.opening_minor, currency)}</p>}
        <form key={current?.id ?? 'open'} onSubmit={(event) => {
          event.preventDefault()
          const data = new FormData(event.currentTarget)
          void run(async () => {
            if (current) await api(`/staff/register-sessions/${current.id}/close`, token, { actual_minor: minor(data.get('amount')), notes: data.get('notes') })
            else await api(`/staff/registers/${register.id}/open`, token, { opening_minor: minor(data.get('amount')) })
          }, current ? 'Register closed.' : 'Register opened.')
        }}>
          <label>{current ? 'Cash counted' : 'Opening float'} ({currency})
            <input name="amount" inputMode="decimal" type="number" min="0" step="0.01" required />
          </label>
          {current && <label>Closing note<input name="notes" maxLength={250} /></label>}
          <button className="primary" disabled={disabled}>{current ? 'Close register' : 'Open register'}</button>
        </form>
        {current && <form onSubmit={(event) => {
          event.preventDefault()
          const form = event.currentTarget
          const fields = new FormData(form)
          void run(async () => {
            const amount = minor(fields.get('amount')) * (fields.get('direction') === 'out' ? -1 : 1)
            const reason = String(fields.get('reason')).trim()
            const previous = adjustment.current
            const key = previous?.session === current.id && previous.amount === amount && previous.reason === reason
              ? previous.key : crypto.randomUUID()
            adjustment.current = { session: current.id, amount, reason, key }
            await api(`/staff/register-sessions/${current.id}/adjustments`, token, { amount_minor: amount, reason, idempotency_key: key })
            adjustment.current = undefined
            form.reset()
          }, 'Cash adjustment recorded.')
        }}>
          <label>Adjustment type<select name="direction"><option value="in">Cash added</option><option value="out">Cash removed</option></select></label>
          <label>Adjustment amount ({currency})<input name="amount" inputMode="decimal" type="number" min="0.01" step="0.01" required /></label>
          <label>Adjustment reason<input name="reason" required maxLength={250} /></label>
          <button disabled={disabled}>Record cash adjustment</button>
        </form>}
        {latest && <p>Last close · {reconciliation(latest)}</p>}
        {latest?.variance_minor ? <p>{latest.variance_reviewed_at ? 'Variance approved' : 'Variance awaiting approval'}</p> : null}
      </article>
    })}
      {!data.registers.length && <p>No active cash registers are configured for this branch.</p>}
    </div>}
    {data.reviews.length > 0 && <section className="staff-cards" aria-label="Register variances awaiting approval">
      {data.reviews.map((session) => <article key={session.id}>
        <h2>{data.registers.find(({ id }) => id === session.cash_register_id)?.name ?? 'Register'} · Shift {session.id}</h2>
        <p>{reconciliation(session)}</p>
        {session.notes && <p>{session.notes}</p>}
        <form onSubmit={(event) => {
          event.preventDefault()
          const note = new FormData(event.currentTarget).get('note')
          void run(async () => {
            await api(`/staff/register-sessions/${session.id}/review`, token, { note })
          }, 'Register variance approved.')
        }}>
          <label>Review note<input name="note" maxLength={250} required /></label>
          <button disabled={disabled}>Approve variance</button>
        </form>
      </article>)}
    </section>}
    {!canRecord && data.reviews.length === 0 && <p>No register variances await approval.</p>}
  </>
}

export function InvoicePanel({ id, token, currency, restaurant, canVerify, canRefund, canPrint, onClose, onUpdate }: {
  id: number; token: string; currency: string; restaurant: string; canVerify: boolean; canRefund: boolean; canPrint: boolean
  onClose: () => void; onUpdate: () => Promise<void>
}) {
  const [invoice, setInvoice] = useState<Invoice>()
  const [method, setMethod] = useState('cash')
  const [busy, setBusy] = useState(false)
  const [status, setStatus] = useState('')
  const [printers, setPrinters] = useState<{ id: number; name: string; is_active: boolean }[]>([])
  const [refundPayment, setRefundPayment] = useState<number>()
  const [refundAttempt, setRefundAttempt] = useState<{ amount_minor: number; reason: string; idempotency_key: string }>()
  const [attempt, setAttempt] = useState<{
    method: string; amount_minor: number; tendered_minor?: number; reference?: string; idempotency_key: string
  }>()

  useEffect(() => {
    const request = new AbortController()
    void api<Invoice>(`/staff/invoices/${id}`, token, undefined, request.signal)
      .then(setInvoice).catch((error: unknown) => { if (!request.signal.aborted) setStatus(errorMessage(error)) })
    return () => request.abort()
  }, [id, token])

  useEffect(() => {
    if (!canPrint || !invoice?.finalized_at) return
    const request = new AbortController()
    void api<{ devices: { id: number; name: string; is_active: boolean }[] }>('/staff/printers', token, undefined, request.signal)
      .then((result) => setPrinters(result.devices))
      .catch((error: unknown) => { if (!request.signal.aborted) setStatus(errorMessage(error)) })
    return () => request.abort()
  }, [canPrint, invoice?.finalized_at, token])

  async function update(action: () => Promise<void>) {
    setBusy(true)
    setStatus('')
    try {
      await action()
      setInvoice(await api<Invoice>(`/staff/invoices/${id}`, token))
      await onUpdate()
    } catch (error) { setStatus(errorMessage(error)) }
    finally { setBusy(false) }
  }

  const payments = invoice?.payments ?? []
  const pendingMinor = payments.filter((payment) => payment.status === 'pending_verification')
    .reduce((sum, payment) => sum + payment.amount_minor, 0)
  const due = (invoice?.total_minor ?? 0) - (invoice?.paid_minor ?? 0)

  function close() {
    if (attempt || refundAttempt || busy) return
    onClose()
  }

  return <dialog className="staff-dialog invoice-dialog" aria-label="Invoice"
    ref={(element) => { if (element && !element.open) element.showModal() }}
    onCancel={(event) => { event.preventDefault(); close() }}>
    <div className="staff-card-head"><h2>{invoice?.number ?? 'Invoice'}</h2><button disabled={busy || !!attempt || !!refundAttempt} onClick={close}>Close</button></div>
    {status && <p role="status" className="notice">{status}</p>}
    {invoice && <>
      <section className="print-invoice">
        <h3>{restaurant} · {invoice.party_label}</h3>
        {invoice.finalized_at && <p className="print-only">{invoice.number} · {new Date(invoice.finalized_at).toLocaleString()}</p>}
        {invoice.lines?.map((line) => <div className="line" key={line.id}><span>{line.qty} × {line.description}</span>{money(line.line_total_minor, currency)}</div>)}
        <div className="line"><span>Invoice total</span><strong>{money(invoice.total_minor, currency)}</strong></div>
        <div className="line"><span>Balance due</span><strong>{money(due, currency)}</strong></div>
        {payments.map((payment) => <div className="line" key={payment.id}>
          <span>{payment.method.toUpperCase()} · {money(payment.amount_minor, currency)}
            <small>{payment.status.replaceAll('_', ' ')}{payment.change_minor > 0 ? ` · Change ${money(payment.change_minor, currency)}` : ''}
              {(payment.refunded_minor ?? 0) > 0 && ` · Refunded ${money(payment.refunded_minor ?? 0, currency)}`}</small>
          </span>
          {canVerify && payment.status === 'pending_verification' && <button disabled={busy || !!attempt} onClick={() => {
            if (window.confirm(`Verify ${money(payment.amount_minor, currency)} against the payment provider reference ${payment.reference ?? ''}?`)) {
              void update(async () => {
                await api(`/staff/payments/${payment.id}/verify`, token, {}, AbortSignal.timeout(8000))
                setStatus('Payment verified.')
              })
            }
          }}>Verify payment</button>}
          {canVerify && payment.status === 'pending_verification' &&
            <button disabled={busy || !!attempt} onClick={() => {
              const reason = window.prompt('Reason for discarding this unverified payment')
              if (reason?.trim()) void update(async () => {
                await api(`/staff/payments/${payment.id}/discard`, token, { reason: reason.trim() }, AbortSignal.timeout(8000))
                setStatus('Unverified payment discarded.')
              })
            }}>Discard unverified payment</button>}
          {canRefund && invoice.finalized_at && payment.status === 'verified' &&
            payment.amount_minor > (payment.refunded_minor ?? 0) && <button className="refund-control"
              disabled={busy || !!attempt || !!refundAttempt} onClick={() => setRefundPayment(payment.id)}>Record refund</button>}
        </div>)}
      </section>
      {refundPayment !== undefined && <form className="payment-form" onSubmit={(event) => {
        event.preventDefault()
        const values = new FormData(event.currentTarget)
        void update(async () => {
          const payload = refundAttempt ?? {
            amount_minor: minor(values.get('refundAmount')),
            reason: String(values.get('reason')).trim(),
            idempotency_key: crypto.randomUUID(),
          }
          setRefundAttempt(payload)
          try {
            await api(`/staff/payments/${refundPayment}/refund`, token, payload, AbortSignal.timeout(8000))
            setRefundAttempt(undefined)
            setRefundPayment(undefined)
            setStatus('Refund recorded.')
          } catch (error) {
            if (error instanceof ApiError && [401, 403, 404, 409, 422].includes(error.status)) setRefundAttempt(undefined)
            throw error
          }
        })
      }}>
        <label>Refund amount ({currency})<input name="refundAmount" type="number" required min="0.01" step="0.01" readOnly={!!refundAttempt} /></label>
        <label>Refund reason<input name="reason" required maxLength={255} readOnly={!!refundAttempt} /></label>
        <p>For digital payments, complete the refund with the provider before recording it here.</p>
        <button className="primary" disabled={busy}>{refundAttempt ? 'Retry same refund' : 'Confirm refund'}</button>
        <button type="button" disabled={busy || !!refundAttempt} onClick={() => setRefundPayment(undefined)}>Cancel refund</button>
      </form>}
      {!invoice.finalized_at && invoice.status !== 'void' && due > pendingMinor && <form className="payment-form" onSubmit={(event) => {
        event.preventDefault()
        const values = new FormData(event.currentTarget)
        void update(async () => {
          const payload = attempt ?? {
            method,
            amount_minor: minor(values.get('amount')),
            ...(method === 'cash' ? { tendered_minor: minor(values.get('tendered')) } :
              { reference: String(values.get('reference')).trim() }),
            idempotency_key: crypto.randomUUID(),
          }
          setAttempt(payload)
          try {
            const payment = await api<Payment>(`/staff/invoices/${id}/pay`, token, payload, AbortSignal.timeout(8000))
            setAttempt(undefined)
            setStatus(payment.status === 'verified' ? 'Payment recorded.' : 'Payment recorded. Manual verification required.')
          } catch (error) {
            if (error instanceof ApiError && [401, 403, 404, 422].includes(error.status)) setAttempt(undefined)
            throw error
          }
        })
      }}>
        <label>Payment method<select value={method} disabled={!!attempt} onChange={(event) => setMethod(event.target.value)}>
          <option value="cash">Cash</option><option value="card">Card</option><option value="raast">Raast</option>
          <option value="bank">Bank transfer</option><option value="wallet">Wallet</option>
        </select></label>
        <label>Amount ({currency})<input name="amount" type="number" key={due - pendingMinor} min="0.01" max={(due - pendingMinor) / 100}
          step="0.01" defaultValue={((due - pendingMinor) / 100).toFixed(2)} required readOnly={!!attempt} /></label>
        {method === 'cash' ? <label>Cash received ({currency})<input name="tendered" type="number" min="0.01" step="0.01" required readOnly={!!attempt} /></label> :
          <label>Provider reference<input name="reference" maxLength={64} required readOnly={!!attempt} /></label>}
        <button className="primary" disabled={busy}>{attempt ? 'Retry same payment' : 'Record payment'}</button>
      </form>}
      {invoice.finalized_at && canPrint && printers.some((printer) => printer.is_active) &&
        <form className="payment-form" onSubmit={(event) => {
          event.preventDefault()
          const printerId = Number(new FormData(event.currentTarget).get('printer'))
          void update(async () => {
            const job = await api<{ id: number; status: string }>(`/staff/invoices/${id}/receipt`, token,
              { printer_id: printerId }, AbortSignal.timeout(8000))
            setStatus(`Receipt job ${job.id} · ${job.status}`)
          })
        }}>
          <label>Receipt printer<select aria-label="Receipt printer" name="printer" required>
            {printers.filter((printer) => printer.is_active).map((printer) =>
              <option key={printer.id} value={printer.id}>{printer.name}</option>)}
          </select></label>
          <button disabled={busy}>Queue receipt</button>
        </form>}
      {invoice.finalized_at && <button className="primary" onClick={() => window.print()}>Print receipt</button>}
    </>}
  </dialog>
}
