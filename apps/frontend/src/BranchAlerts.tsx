import { useCallback, useEffect, useState } from 'react'
import { api, errorMessage } from './api'

type Alert = { id: number; title: string; body: string | null; severity: string; created_at: string; acknowledged_at: string | null }

export default function BranchAlerts({ token }: { token: string }) {
  const [alerts, setAlerts] = useState<Alert[]>()
  const [message, setMessage] = useState('')
  const [busy, setBusy] = useState(false)
  const refresh = useCallback(async () => {
    try {
      setAlerts(await api<Alert[]>('/staff/notifications', token, undefined, AbortSignal.timeout(6000)))
    } catch (error) { setMessage(errorMessage(error)) }
  }, [token])
  useEffect(() => {
    void Promise.resolve().then(refresh)
    const interval = window.setInterval(() => void refresh(), 12000)
    return () => window.clearInterval(interval)
  }, [refresh])

  return <section>
    {message && <p role="status" className="notice">{message}</p>}
    {alerts?.length === 0 && <p>No branch notifications.</p>}
    <div className="staff-cards">{alerts?.map((alert) => <article key={alert.id}>
      <div className="staff-card-head"><h2>{alert.title}</h2><span className="status-pill">{alert.severity}</span></div>
      <small>{new Date(alert.created_at).toLocaleString()}</small>
      {alert.body && <p>{alert.body}</p>}
      {alert.acknowledged_at ? <p>Acknowledged for branch</p> : <button disabled={busy} onClick={() => {
        setBusy(true)
        setMessage('')
        void api(`/staff/notifications/${alert.id}/acknowledge`, token, {}, AbortSignal.timeout(8000))
          .then(refresh).catch((error: unknown) => setMessage(errorMessage(error))).finally(() => setBusy(false))
      }}>Acknowledge for branch</button>}
    </article>)}</div>
  </section>
}
