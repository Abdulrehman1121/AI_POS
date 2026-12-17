import { useCallback, useEffect, useState } from 'react'
import { api, ApiError, errorMessage, money } from './api'

type Named = { id: number; name: string }
type PurchaseItem = { id: number; ingredient_id: number; quantity_base: number; received_quantity: number; unit_cost_minor: number }
type SupplierPayment = { id: number; amount_minor: number; method: string; reference: string | null }
type Purchase = { id: number; number: string; supplier_id: number; status: string; total_minor: number; items: PurchaseItem[]; paid_minor: number | null; supplier_payments?: SupplierPayment[] }
type ReceiptRequest = { location_id: number; expires_on: string | null; idempotency_key: string; lines: Pick<Line, 'ingredient_id' | 'quantity_base'>[] }
type Purchases = { orders: Purchase[]; suppliers: Named[]; ingredients: Named[]; locations: Named[]; business_date: string }
type Line = { ingredient_id: number; quantity_base: number; unit_cost_minor: number }
type Submission = { supplier_id: number; lines: Line[]; idempotency_key: string }

export default function PurchasingPanel({ token, currency, canPurchase, canPay }: {
  token: string; currency: string; canPurchase: boolean; canPay: boolean
}) {
  const [data, setData] = useState<Purchases>()
  const [notice, setNotice] = useState('')
  const [busy, setBusy] = useState(false)
  const [lastLine, setLastLine] = useState(1)
  const [lines, setLines] = useState([0])
  const [draft, setDraft] = useState<Submission>()

  const refresh = useCallback(async () => {
    setData(await api<Purchases>('/staff/purchases', token, undefined, AbortSignal.timeout(8000)))
  }, [token])
  useEffect(() => {
    void Promise.resolve().then(refresh).catch((error: unknown) => setNotice(errorMessage(error)))
  }, [refresh])

  async function update(task: () => Promise<void>, message: string) {
    setBusy(true)
    setNotice('')
    try {
      await task()
      await refresh()
      setNotice(message)
    } catch (error) {
      setNotice(errorMessage(error))
    } finally {
      setBusy(false)
    }
  }

  return <section>
    {notice && <p className="notice" role="status">{notice}</p>}
    {canPurchase && <>
    <form className="panel" onSubmit={(event) => {
      event.preventDefault()
      const form = event.currentTarget
      const fields = new FormData(form)
      void update(async () => {
        await api('/staff/suppliers', token, { name: String(fields.get('supplier')).trim() }, AbortSignal.timeout(8000))
        form.reset()
      }, 'Supplier saved.')
    }}>
      <label>New supplier<input name="supplier" required maxLength={120} /></label>
      <button disabled={busy} className="primary">Add supplier</button>
    </form>
    <form className="panel" onSubmit={(event) => {
      event.preventDefault()
      const form = event.currentTarget
      const values = new FormData(form)
      const request = draft ?? {
        supplier_id: Number(values.get('supplier_id')),
        lines: lines.map((line) => ({
          ingredient_id: Number(values.get(`ingredient-${line}`)),
          quantity_base: Number(values.get(`quantity-${line}`)),
          unit_cost_minor: Number(values.get(`cost-${line}`)),
        })),
        idempotency_key: crypto.randomUUID(),
      }
      setDraft(request)
      void update(async () => {
        try {
          await api('/staff/purchases', token, request, AbortSignal.timeout(8000))
          form.reset()
          setLines([0])
          setDraft(undefined)
        } catch (error) {
          if (error instanceof ApiError && [401, 403, 404, 409, 422].includes(error.status)) setDraft(undefined)
          throw error
        }
      }, 'Purchase drafted.')
    }}>
      <h2>New purchase</h2>
      <label>Supplier<select aria-label="Purchase supplier" name="supplier_id" required disabled={!!draft}>
        <option value="">Select supplier</option>
        {data?.suppliers.map((supplier) => <option key={supplier.id} value={supplier.id}>{supplier.name}</option>)}
      </select></label>
      {lines.map((line, index) => <fieldset key={line} disabled={!!draft}>
        <legend>Line {index + 1}</legend>
        <label>Ingredient<select aria-label={`Ingredient for line ${index + 1}`} name={`ingredient-${line}`} required>
          <option value="">Select ingredient</option>
          {data?.ingredients.map((ingredient) => <option key={ingredient.id} value={ingredient.id}>{ingredient.name}</option>)}
        </select></label>
        <label>Quantity in base units<input name={`quantity-${line}`} type="number" min={1} max={1000000} required /></label>
        <label>Cost in minor units per base unit<input name={`cost-${line}`} type="number" min={0} max={1000000} required /></label>
        {lines.length > 1 && <button type="button" onClick={() => setLines(lines.filter((value) => value !== line))}>Remove line</button>}
      </fieldset>)}
      <button type="button" disabled={!!draft || lines.length >= 30} onClick={() => {
        setLines([...lines, lastLine])
        setLastLine(lastLine + 1)
      }}>Add line</button>
      <button disabled={busy} className="primary">{draft ? 'Retry same purchase' : 'Create purchase'}</button>
    </form>
    </>}
    <div className="staff-cards">{data?.orders.map((order) => <article key={order.id}>
      <h2>{order.number}</h2>
      <p>{data.suppliers.find((supplier) => supplier.id === order.supplier_id)?.name ?? 'Supplier'} · {money(order.total_minor, currency)} · {order.status.replaceAll('_', ' ')}</p>
      {canPurchase && order.status === 'draft' && <button disabled={busy} onClick={() => void update(async () => {
        await api(`/staff/purchases/${order.id}/approve`, token, {}, AbortSignal.timeout(8000))
      }, 'Purchase approved.')}>Approve purchase</button>}
      {canPurchase && ['approved', 'partially_received'].includes(order.status) && <ReceivePurchase
        order={order} locations={data.locations} ingredients={data.ingredients} token={token} busy={busy} update={update} />}
      {['partially_received', 'received'].includes(order.status) && <PurchasePayments order={order}
        token={token} currency={currency} day={data.business_date} canPay={canPay} busy={busy} update={update} />}
    </article>)}</div>
  </section>
}

function ReceivePurchase({ order, locations, ingredients, token, busy, update }: {
  order: Purchase; locations: Named[]; ingredients: Named[]; token: string; busy: boolean
  update: (task: () => Promise<void>, message: string) => Promise<void>
}) {
  const [pending, setPending] = useState<ReceiptRequest>()
  const outstanding = order.items.filter((item) => Number(item.received_quantity) < item.quantity_base)
  return <form onSubmit={(event) => {
    event.preventDefault()
    const form = event.currentTarget
    const fields = new FormData(form)
    const request = pending ?? {
      location_id: Number(fields.get('location_id')),
      expires_on: String(fields.get('expires_on')) || null,
      idempotency_key: crypto.randomUUID(),
      lines: outstanding.map((item) => ({
        ingredient_id: item.ingredient_id, quantity_base: Number(fields.get(`receive-${item.id}`)),
      })).filter((item) => item.quantity_base > 0),
    }
    setPending(request)
    void update(async () => {
      try {
        if (!request.lines.length) throw new ApiError(422, 'Enter a quantity for at least one ingredient.')
        await api(`/staff/purchases/${order.id}/receive`, token, request, AbortSignal.timeout(8000))
        setPending(undefined)
        form.reset()
      } catch (error) {
        if (error instanceof ApiError && [401, 403, 404, 409, 422].includes(error.status)) setPending(undefined)
        throw error
      }
    }, 'Stock received.')
  }}>
    <fieldset disabled={busy || !!pending}>
      <legend>Incoming stock</legend>
      <label>Receive into<select aria-label="Stock location" name="location_id" required>
        <option value="">Select stock location</option>
        {locations.map((location) => <option key={location.id} value={location.id}>{location.name}</option>)}
      </select></label>
      <label>Batch expiry date<input name="expires_on" type="date" /></label>
      {outstanding.map((item) => {
        const remaining = item.quantity_base - Number(item.received_quantity)
        return <label key={`${item.id}-${remaining}`}>
          Receive {ingredients.find(({ id }) => id === item.ingredient_id)?.name ?? `ingredient ${item.ingredient_id}`} ({remaining} remaining)
          <input name={`receive-${item.id}`} type="number" min={0} max={remaining} step={1} defaultValue={remaining} />
        </label>
      })}
    </fieldset>
    <button className="primary" disabled={busy}>{pending ? 'Retry same receipt' : 'Receive purchase'}</button>
  </form>
}

const methods: Record<string, string> = { bank: 'Bank transfer', raast: 'Raast', cheque: 'Cheque', cash_external: 'Cash paid outside the register' }

function PurchasePayments({ order, token, currency, day, canPay, busy, update }: {
  order: Purchase; token: string; currency: string; day: string; canPay: boolean; busy: boolean
  update: (task: () => Promise<void>, message: string) => Promise<void>
}) {
  const [pending, setPending] = useState<{ amount_minor: number; method: string; reference: string | null; paid_on: string; idempotency_key: string }>()
  const paid = Number(order.paid_minor ?? 0)
  const receivedValue = order.items.reduce((value, item) => value + Number(item.received_quantity) * item.unit_cost_minor, 0)
  const outstanding = receivedValue - paid
  const formatMoney = (minor: number) => new Intl.NumberFormat('en-PK', {
    style: 'currency', currency, minimumFractionDigits: 2, maximumFractionDigits: 2,
  }).format(minor / 100)
  return <section>
    <p>Supplier paid {formatMoney(paid)} · Due for received stock {formatMoney(outstanding)}</p>
    {order.supplier_payments?.map((payment) => <p key={payment.id}>{formatMoney(payment.amount_minor)} · {methods[payment.method]}{payment.reference && ` · ${payment.reference}`}</p>)}
    {canPay && (outstanding > 0 || pending) && <form onSubmit={(event) => {
      event.preventDefault()
      const form = event.currentTarget
      const fields = new FormData(form)
      const request = pending ?? {
        amount_minor: Math.round(Number(fields.get('amount')) * 100),
        method: String(fields.get('method')), reference: String(fields.get('reference')).trim() || null,
        paid_on: String(fields.get('paid_on')), idempotency_key: crypto.randomUUID(),
      }
      setPending(request)
      void update(async () => {
        try {
          await api(`/staff/purchases/${order.id}/payments`, token, request, AbortSignal.timeout(8000))
          setPending(undefined)
          form.reset()
        } catch (error) {
          if (error instanceof ApiError && [401, 403, 404, 409, 422].includes(error.status)) setPending(undefined)
          throw error
        }
      }, 'Supplier payment recorded.')
    }}>
      <fieldset disabled={busy || !!pending}>
        <legend>Record supplier payment</legend>
        <label>Supplier payment amount ({currency})<input name="amount" type="number" min="0.01" max={(outstanding / 100).toFixed(2)} step="0.01" required /></label>
        <label>Supplier payment method<select aria-label="Supplier payment method" name="method">{Object.entries(methods).map(([method, label]) => <option key={method} value={method}>{label}</option>)}</select></label>
        <label>Supplier payment reference<input name="reference" maxLength={64} /></label>
        <label>Supplier payment date<input type="date" name="paid_on" max={day} defaultValue={day} required /></label>
      </fieldset>
      <button className="primary" disabled={busy}>{pending ? 'Retry same supplier payment' : 'Record supplier payment'}</button>
    </form>}
  </section>
}
