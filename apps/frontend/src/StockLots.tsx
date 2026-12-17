import { useEffect, useRef, useState, type FormEvent } from 'react'
import { api, errorMessage } from './api'

export type StockBalance = {
  id: number; location: string; ingredient: string; quantity_base: number; reorder_level: number; unit: string
}

type Lot = { id: number; quantity_remaining: number; expires_on: string | null; unit_cost_minor: number }
type LotData = { date: string; lots: Lot[] }

export default function StockLots({ balance, currency, token, onSaved, onClose }: {
  balance: StockBalance; currency: string; token: string; onSaved: () => void; onClose: () => void
}) {
  const [data, setData] = useState<LotData>()
  const [action, setAction] = useState<'add' | 'discard'>('add')
  const [busy, setBusy] = useState(false)
  const [notice, setNotice] = useState('')
  const [failure, setFailure] = useState('')
  const attempt = useRef<{ payload: string; key: string } | undefined>(undefined)
  const endpoint = `/staff/inventory/balances/${balance.id}`
  const costFormat = new Intl.NumberFormat('en-PK', { style: 'currency', currency, minimumFractionDigits: 2, maximumFractionDigits: 2 })

  useEffect(() => {
    const controller = new AbortController()
    void api<LotData>(`${endpoint}/lots`, token, undefined, controller.signal)
      .then(setData).catch((error: unknown) => {
        if (!controller.signal.aborted) setFailure(errorMessage(error))
      })
    return () => controller.abort()
  }, [endpoint, token])

  async function adjust(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    const form = event.currentTarget
    const values = new FormData(form)
    const payload = {
      action, reason: String(values.get('reason')).trim(), quantity: Number(values.get('quantity')),
      ...(action === 'discard' ? { lot_id: Number(values.get('lot')) } : {
        unit_cost_minor: Math.round(Number(values.get('cost')) * 100),
        expires_on: values.get('expiry') || null,
      }),
    }
    const serialized = JSON.stringify(payload)
    const key = attempt.current?.payload === serialized ? attempt.current.key : crypto.randomUUID()
    attempt.current = { payload: serialized, key }
    setBusy(true)
    setNotice('')
    setFailure('')
    try {
      await api(`${endpoint}/adjustments`, token, { ...payload, idempotency_key: key }, AbortSignal.timeout(8000))
      attempt.current = undefined
      form.reset()
      onSaved()
      setNotice('Stock adjustment recorded.')
      setData(await api<LotData>(`${endpoint}/lots`, token, undefined, AbortSignal.timeout(8000)))
    } catch (error) { setFailure(errorMessage(error)) }
    finally { setBusy(false) }
  }

  return <section className="panel" aria-label={`Stock lots for ${balance.ingredient} at ${balance.location}`}>
    <div className="staff-toolbar"><h2>{balance.ingredient} · {balance.location}</h2><button onClick={onClose} disabled={busy}>Close lots</button></div>
    {notice && <p role="status">{notice}</p>}
    {failure && <p role="alert">{failure}</p>}
    {data && <>
      <ul>{data.lots.map((lot) => <li key={lot.id}>
        Lot {lot.id} · {lot.quantity_remaining} {balance.unit} · {costFormat.format(lot.unit_cost_minor / 100)} per {balance.unit}
        {lot.expires_on && ` · ${lot.expires_on < data.date ? 'Expired' : 'Expires'} ${lot.expires_on}`}
      </li>)}</ul>
      {data.lots.length === 0 && <p>No stock remains in the recorded lots.</p>}
      <form onSubmit={(event) => void adjust(event)}>
        <label>Stock adjustment type<select aria-label="Stock adjustment type" value={action} onChange={(event) => {
          setAction(event.target.value === 'discard' ? 'discard' : 'add')
        }} disabled={busy}>
          <option value="add">Add stock</option>
          <option value="discard" disabled={data.lots.length === 0}>Discard from a lot</option>
        </select></label>
        {action === 'add' ? <>
          <label>Unit cost ({currency})<input name="cost" type="number" min={0} max={999999.99} step="0.01" required /></label>
          <label>Expiry date<input name="expiry" type="date" min={data.date} /></label>
        </> : <label>Lot to discard from<select aria-label="Lot to discard from" name="lot" required>
          <option value="">Select a lot</option>
          {data.lots.map((lot) => <option key={lot.id} value={lot.id}>Lot {lot.id} · {lot.quantity_remaining} {balance.unit}</option>)}
        </select></label>}
        <label>Stock adjustment quantity ({balance.unit})<input name="quantity" type="number" min={1} max={100000000} step={1} required /></label>
        <label>Stock adjustment reason<input name="reason" maxLength={250} required /></label>
        <button disabled={busy}>Record stock adjustment</button>
      </form>
    </>}
  </section>
}
