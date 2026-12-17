import { useCallback, useEffect, useRef, useState } from 'react'
import { api, ApiError, errorMessage } from './api'
import ShiftSchedule from './ShiftSchedule'

type Shift = { id: number; started_at: string; ended_at: string | null; employee?: { id: number; name: string } }
type Attendance = { timezone: string; open: Shift | null; history: Shift[]; branch: Shift[] }

export default function AttendancePanel({ token, canManage }: { token: string; canManage: boolean }) {
  const [data, setData] = useState<Attendance>()
  const [working, setWorking] = useState(false)
  const [result, setResult] = useState('')
  const key = useRef<string | null>(null)
  const latestRead = useRef(0)
  const refresh = useCallback(async (signal: AbortSignal = AbortSignal.timeout(8000)) => {
    const read = ++latestRead.current
    const response = await api<Attendance>('/staff/attendance', token, undefined, signal)
    if (read === latestRead.current) setData(response)
  }, [token])

  useEffect(() => {
    const controller = new AbortController()
    const load = () => void refresh(AbortSignal.any([controller.signal, AbortSignal.timeout(8000)])).catch((error: unknown) => {
      if (!controller.signal.aborted) setResult(errorMessage(error))
    })
    load()
    const timer = window.setInterval(load, 10000)
    return () => {
      controller.abort()
      window.clearInterval(timer)
    }
  }, [refresh])

  async function submit(path: string, fields: Record<string, unknown>, message: string) {
    setWorking(true)
    setResult('')
    try {
      await api('/staff/attendance' + path, token, fields, AbortSignal.timeout(8000))
      key.current = null
      await refresh()
      setResult(message)
    } catch (error) {
      if (error instanceof ApiError && [401, 403, 404, 409, 422].includes(error.status)) key.current = null
      setResult(errorMessage(error))
    } finally {
      setWorking(false)
    }
  }

  const format = (value: string) => new Intl.DateTimeFormat(undefined, {
    dateStyle: 'medium', timeStyle: 'short', timeZone: data?.timezone,
  }).format(new Date(value))
  return <section>
    {result && <p role="status" className="notice">{result}</p>}
    {data && <>
      <section className="panel" aria-label="My attendance">
        <h2>My attendance</h2>
        {data.open ? <p>Clocked in since {format(data.open.started_at)}</p> : <p>Clocked out</p>}
        <button disabled={working} onClick={() => {
          if (data.open) void submit(`/${data.open.id}/clock-out`, {}, 'Shift ended.')
          else {
            key.current ??= crypto.randomUUID()
            void submit('/clock-in', { idempotency_key: key.current }, 'Shift started.')
          }
        }}>{data.open ? 'Clock out' : 'Clock in'}</button>
        {data.history.length > 0 && <ul>{data.history.map((shift) => <li key={shift.id}>
          {format(shift.started_at)} to {format(shift.ended_at!)}
        </li>)}</ul>}
      </section>
      {canManage && <section className="panel" aria-label="Branch attendance">
        <h2>Branch attendance</h2>
        {data.branch.length === 0 && <p>No attendance has been recorded at this branch.</p>}
        <div className="staff-cards">{data.branch.map((shift) => <article key={shift.id}>
          <h3>{shift.employee?.name ?? 'Staff member'}</h3>
          <p>{format(shift.started_at)} · {shift.ended_at ? format(shift.ended_at) : 'Clocked in'}</p>
          {!shift.ended_at && shift.id !== data.open?.id && <form onSubmit={(event) => {
            event.preventDefault()
            const reason = new FormData(event.currentTarget).get('reason')
            void submit(`/${shift.id}/clock-out`, { reason }, 'Employee shift ended.')
          }}>
            <label>Reason for closing shift<input name="reason" maxLength={250} required /></label>
            <button disabled={working}>End employee shift</button>
          </form>}
        </article>)}</div>
      </section>}
    </>}
    <ShiftSchedule token={token} canManage={canManage} />
  </section>
}
