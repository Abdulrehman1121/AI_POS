import { useCallback, useEffect, useState, type FormEvent } from 'react'
import { api, errorMessage, money } from './api'

export type DeliveryOptions = {
  enabled: boolean
  zones: { id: number; name: string; fee_minor: number; min_order_minor: number }[]
}

type Dispatch = {
  id: number; number: string; channel: 'pickup' | 'delivery'; status: string
  delivery_area?: string; fulfillment_details?: { name: string; phone?: string; address?: string }
}

export default function DispatchDesk({ token, currency, canConfigure }: { token: string; currency: string; canConfigure: boolean }) {
  const [orders, setOrders] = useState<Dispatch[]>([])
  const [options, setOptions] = useState<DeliveryOptions>()
  const [notice, setNotice] = useState('')
  const [busy, setBusy] = useState(false)

  const refresh = useCallback(async () => {
    try {
      const [records, settings] = await Promise.all([
        api<Dispatch[]>('/staff/dispatch', token, undefined, AbortSignal.timeout(8000)),
        api<DeliveryOptions>('/staff/delivery/options', token, undefined, AbortSignal.timeout(8000)),
      ])
      setOrders(records)
      setOptions(settings)
    } catch (error) { setNotice(errorMessage(error)) }
  }, [token])

  useEffect(() => {
    void Promise.resolve().then(refresh)
    const timer = setInterval(() => void refresh(), 10000)
    return () => clearInterval(timer)
  }, [refresh])

  async function run(action: () => Promise<void>, success: string) {
    setBusy(true)
    setNotice('')
    try {
      await action()
      await refresh()
      setNotice(success)
    } catch (error) { setNotice(errorMessage(error)) }
    finally { setBusy(false) }
  }

  function createZone(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    const form = event.currentTarget
    const data = new FormData(form)
    void run(async () => {
      await api('/staff/delivery/zones', token, {
        name: data.get('name'), fee_minor: Math.round(Number(data.get('fee')) * 100),
        min_order_minor: Math.round(Number(data.get('minimum')) * 100),
      }, AbortSignal.timeout(8000))
      form.reset()
    }, 'Delivery zone saved.')
  }

  return <section>
    {notice && <p role="status" className="notice">{notice}</p>}
    {canConfigure && options && <>
      <div className="staff-actions">
        <p>Branch pickup and delivery {options.enabled ? 'enabled' : 'disabled'}</p>
        <button disabled={busy} onClick={() => void run(async () => {
          await api('/staff/delivery/settings', token, { enabled: !options.enabled }, AbortSignal.timeout(8000))
        }, 'Dispatch settings saved.')}>{options.enabled ? 'Disable new dispatch orders' : 'Enable dispatch orders'}</button>
      </div>
      <form className="panel" onSubmit={createZone}>
        <label>Delivery zone name<input name="name" required maxLength={100} /></label>
        <label>Delivery fee ({currency})<input name="fee" type="number" min={0} max={999999.99} step="0.01" defaultValue={0} required /></label>
        <label>Minimum order ({currency})<input name="minimum" type="number" min={0} max={999999.99} step="0.01" defaultValue={0} required /></label>
        <button className="primary" disabled={busy}>Add delivery zone</button>
      </form>
      {options.zones.map((zone) => <p key={zone.id}>{zone.name} · Fee {money(zone.fee_minor, currency)} · Minimum {money(zone.min_order_minor, currency)}</p>)}
    </>}
    <div className="staff-cards">{orders.map((order) => <article key={order.id}>
      <h2>{order.number}</h2>
      <p>{order.channel} · {order.status}</p>
      {order.fulfillment_details && <p>{order.fulfillment_details.name} {order.fulfillment_details.phone && `· ${order.fulfillment_details.phone}`}</p>}
      {order.delivery_area && <p>{order.delivery_area} · {order.fulfillment_details?.address}</p>}
      {order.status === 'ready' && <form onSubmit={(event) => {
        event.preventDefault()
        const code = new FormData(event.currentTarget).get('pickup')
        void run(async () => {
          await api(`/staff/dispatch/${order.id}/complete`, token, { pickup_token: code }, AbortSignal.timeout(8000))
        }, 'Order handed over.')
      }}>
        {order.channel === 'pickup' && <label>Customer pickup code<input name="pickup" required maxLength={16} /></label>}
        <button disabled={busy}>Confirm handover</button>
      </form>}
    </article>)}</div>
    {orders.length === 0 && <p>No active pickup or delivery orders.</p>}
  </section>
}
