import { useCallback, useEffect, useState } from 'react'
import { api, ApiError, errorMessage, money } from './api'

type Named = { id: number; name: string }
type Purchase = { id: number; number: string; supplier_id: number; status: string; total_minor: number }
type Purchases = { orders: Purchase[]; suppliers: Named[]; ingredients: Named[]; locations: Named[] }
type Line = { ingredient_id: number; quantity_base: number; unit_cost_minor: number }
type Submission = { supplier_id: number; lines: Line[]; idempotency_key: string }

export default function PurchasingPanel({ token, currency }: { token: string; currency: string }) {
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
    <div className="staff-cards">{data?.orders.map((order) => <article key={order.id}>
      <h2>{order.number}</h2>
      <p>{data.suppliers.find((supplier) => supplier.id === order.supplier_id)?.name ?? 'Supplier'} · {money(order.total_minor, currency)} · {order.status}</p>
      {order.status === 'draft' && <button disabled={busy} onClick={() => void update(async () => {
        await api(`/staff/purchases/${order.id}/approve`, token, {}, AbortSignal.timeout(8000))
      }, 'Purchase approved.')}>Approve purchase</button>}
      {order.status === 'approved' && <form onSubmit={(event) => {
        event.preventDefault()
        const fields = new FormData(event.currentTarget)
        void update(async () => {
          await api(`/staff/purchases/${order.id}/receive`, token, {
            location_id: Number(fields.get('location_id')),
            expires_on: fields.get('expires_on') || null,
          }, AbortSignal.timeout(8000))
        }, 'Stock received.')
      }}>
        <label>Receive into<select aria-label="Stock location" name="location_id" required>
          <option value="">Select stock location</option>
          {data.locations.map((location) => <option key={location.id} value={location.id}>{location.name}</option>)}
        </select></label>
        <label>Batch expiry date<input name="expires_on" type="date" /></label>
        <button className="primary" disabled={busy}>Receive purchase</button>
      </form>}
    </article>)}</div>
  </section>
}
