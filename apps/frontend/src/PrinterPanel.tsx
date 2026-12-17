import { useCallback, useEffect, useState } from 'react'
import { api, errorMessage } from './api'

type PrintQueue = {
  devices: { id: number; name: string; is_active: boolean }[]
  jobs: { id: number; printer_id: number; status: string; attempts: number; last_error: string | null }[]
}

export default function PrinterPanel({ token, canConfigure }: { token: string; canConfigure: boolean }) {
  const [queue, setQueue] = useState<PrintQueue>()
  const [message, setMessage] = useState('')
  const [busy, setBusy] = useState(false)

  const refresh = useCallback(async () => {
    try { setQueue(await api<PrintQueue>('/staff/printers', token, undefined, AbortSignal.timeout(6000))) }
    catch (error) { setMessage(errorMessage(error)) }
  }, [token])
  useEffect(() => {
    void Promise.resolve().then(refresh)
    const timer = setInterval(() => void refresh(), 8000)
    return () => clearInterval(timer)
  }, [refresh])

  async function run(task: () => Promise<void>) {
    setBusy(true)
    setMessage('')
    try { await task(); await refresh() }
    catch (error) { setMessage(errorMessage(error)) }
    finally { setBusy(false) }
  }

  return <section>
    {message && <p className="notice" role="status">{message}</p>}
    {canConfigure && <form className="panel" onSubmit={(event) => {
      event.preventDefault()
      const form = event.currentTarget
      const fields = new FormData(form)
      void run(async () => {
        await api('/staff/printers', token, Object.fromEntries(fields), AbortSignal.timeout(8000))
        form.reset()
      })
    }}>
      <label>Printer name<input name="name" required maxLength={120} /></label>
      <label>Printer LAN IPv4 address<input name="host" required maxLength={15} placeholder="192.168.1.20" /></label>
      <button className="primary" disabled={busy}>Add printer</button>
    </form>}
    <h2>Receipt queue</h2>
    {queue?.devices.map((device) => <p key={device.id}>{device.name} · {device.is_active ? 'Active' : 'Inactive'}</p>)}
    <div className="staff-cards">{queue?.jobs.map((job) => <article key={job.id}>
      <h3>Receipt job {job.id}</h3>
      <p>{queue.devices.find((device) => device.id === job.printer_id)?.name} · {job.status} · {job.attempts} attempts</p>
      {job.last_error && <small>{job.last_error}</small>}
      {job.status === 'failed' && <button disabled={busy} onClick={() => void run(async () => {
        await api(`/staff/print-jobs/${job.id}/retry`, token, {}, AbortSignal.timeout(8000))
      })}>Retry failed connection</button>}
    </article>)}</div>
    {queue?.jobs.length === 0 && <p>No receipts in the queue.</p>}
  </section>
}
