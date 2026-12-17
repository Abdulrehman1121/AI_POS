import { useState } from 'react'
import { api, errorMessage, money } from './api'

type History = {
  timezone: string
  orders: { id: number; number: string; status: string; channel: string; total_minor: number; created_at: string }[]
  loyalty: { id: number; points: number; reason: string; created_at: string }[]
}

export default function CustomerHistory({ id, token, currency }: { id: number; token: string; currency: string }) {
  const [data, setData] = useState<History>()
  const [error, setError] = useState('')
  const date = (value: string) => new Intl.DateTimeFormat(undefined, {
    timeZone: data?.timezone, dateStyle: 'medium', timeStyle: 'short',
  }).format(new Date(value))

  return <details onToggle={(event) => {
    if (!event.currentTarget.open) return
    setError('')
    void api<History>(`/staff/customers/${id}/history`, token, undefined, AbortSignal.timeout(8000))
      .then(setData).catch((problem: unknown) => setError(errorMessage(problem)))
  }}>
    <summary>Customer history</summary>
    {error && <p role="alert">{error}</p>}
    {data && <>
      <h3>Recent orders at this branch</h3>
      {data.orders.length ? <ul>{data.orders.map((order) => <li key={order.id}>
        {order.number} · {order.status.replaceAll('_', ' ')} · {money(order.total_minor, currency)} · {date(order.created_at)}
      </li>)}</ul> : <p>No linked orders at this branch.</p>}
      <h3>Recent loyalty activity</h3>
      {data.loyalty.length ? <ul>{data.loyalty.map((entry) => <li key={entry.id}>
        {entry.points > 0 ? '+' : ''}{entry.points} points · {entry.reason.replaceAll('_', ' ')} · {date(entry.created_at)}
      </li>)}</ul> : <p>No loyalty activity.</p>}
    </>}
  </details>
}
