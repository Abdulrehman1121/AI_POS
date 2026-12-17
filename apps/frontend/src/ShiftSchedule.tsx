import { useCallback, useEffect, useRef, useState, type FormEvent } from 'react'
import { api, ApiError, errorMessage } from './api'

type ScheduledShift = {
  id: number; user_id: number; starts_at: string; ends_at: string;
  employee?: { id: number; name: string }
}
type Schedule = { timezone: string; mine: ScheduledShift[]; branch: ScheduledShift[]; employees: { id: number; name: string }[] }

function localInput(value: string, timezone: string) {
  const fields = Object.fromEntries(new Intl.DateTimeFormat('en-GB', {
    timeZone: timezone, year: 'numeric', month: '2-digit', day: '2-digit',
    hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
  }).formatToParts(new Date(value)).map(({ type, value }) => [type, value]))
  return `${fields.year}-${fields.month}-${fields.day}T${fields.hour}:${fields.minute}`
}

export default function ShiftSchedule({ token, canManage }: { token: string; canManage: boolean }) {
  const [data, setData] = useState<Schedule>()
  const [editing, edit] = useState<ScheduledShift>()
  const [working, setWorking] = useState(false)
  const [notice, setNotice] = useState('')
  const retry = useRef<{ fields: string; key: string } | undefined>(undefined)
  const refresh = useCallback(async (signal: AbortSignal = AbortSignal.timeout(8000)) => {
    setData(await api<Schedule>('/staff/shifts', token, undefined, signal))
  }, [token])

  useEffect(() => {
    const request = new AbortController()
    void refresh(request.signal).catch((error: unknown) => {
      if (!request.signal.aborted) setNotice(errorMessage(error))
    })
    return () => request.abort()
  }, [refresh])

  async function submit(path: string, payload: object, message: string, done?: () => void) {
    setWorking(true)
    setNotice('')
    try {
      await api('/staff/shifts' + path, token, payload, AbortSignal.timeout(8000))
      retry.current = undefined
      done?.()
      await refresh()
      setNotice(message)
    } catch (error) {
      if (error instanceof ApiError && [401, 403, 404, 409, 422].includes(error.status)) retry.current = undefined
      setNotice(errorMessage(error))
    } finally {
      setWorking(false)
    }
  }

  function save(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    const form = event.currentTarget
    const values = new FormData(form)
    const times = { starts_at: values.get('starts_at'), ends_at: values.get('ends_at') }
    if (editing) {
      void submit(`/${editing.id}`, {
        ...times, previous_start: Math.floor(Date.parse(editing.starts_at) / 1000),
        previous_end: Math.floor(Date.parse(editing.ends_at) / 1000),
      }, 'Shift updated.', () => edit(undefined))
      return
    }
    const fields = { ...times, staff_id: Number(values.get('employee')) }
    const serialized = JSON.stringify(fields)
    const key = retry.current?.fields === serialized ? retry.current.key : crypto.randomUUID()
    retry.current = { fields: serialized, key }
    void submit('', { ...fields, idempotency_key: key }, 'Shift scheduled.', () => form.reset())
  }

  const range = (shift: ScheduledShift) => {
    const format = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short', timeZone: data?.timezone })
    return `${format.format(new Date(shift.starts_at))} to ${format.format(new Date(shift.ends_at))}`
  }

  return <section className="panel" aria-label="Work schedule">
    <h2>Work schedule</h2>
    {notice && <p role="status" className="notice">{notice}</p>}
    {data && <>
      <h3>My upcoming shifts</h3>
      {data.mine.length > 0 ? <ul>{data.mine.map((shift) => <li key={shift.id}>{range(shift)}</li>)}</ul> : <p>No upcoming shifts.</p>}
      {canManage && <>
        <h3>{editing ? 'Reschedule shift' : 'Schedule a shift'}</h3>
        <p>Times use {data.timezone}.</p>
        <form key={editing?.id ?? 'new'} onSubmit={save}>
          {editing ? <p>{editing.employee?.name ?? 'Staff member'}</p> : <label>Employee for shift
            <select aria-label="Employee for shift" name="employee" defaultValue="" required>
              <option value="">Select employee</option>
              {data.employees.map((person) => <option key={person.id} value={person.id}>{person.name}</option>)}
            </select>
          </label>}
          <label>Shift start<input type="datetime-local" name="starts_at" defaultValue={editing && localInput(editing.starts_at, data.timezone)} required /></label>
          <label>Shift end<input type="datetime-local" name="ends_at" defaultValue={editing && localInput(editing.ends_at, data.timezone)} required /></label>
          <button disabled={working}>{editing ? 'Save shift changes' : 'Schedule shift'}</button>
          {editing && <button disabled={working} type="button" onClick={() => edit(undefined)}>Close shift editor</button>}
        </form>
        <h3>Branch schedule</h3>
        <div className="staff-cards">{data.branch.map((shift) => <article key={shift.id}>
          <h4>{shift.employee?.name ?? 'Staff member'}</h4>
          <p>{range(shift)}</p>
          {Date.parse(shift.starts_at) > Date.now() && <div className="staff-actions">
            <button disabled={working} onClick={() => edit(shift)}>Edit shift</button>
            <button disabled={working} onClick={() => {
              if (window.confirm('Cancel this scheduled shift?')) {
                void submit(`/${shift.id}/cancel`, {}, 'Shift cancelled.', () => {
                  if (editing?.id === shift.id) edit(undefined)
                })
              }
            }}>Cancel shift</button>
          </div>}
        </article>)}</div>
      </>}
    </>}
  </section>
}
