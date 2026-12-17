import { useCallback, useEffect, useState } from 'react'
import { api, errorMessage } from './api'

type Bookings = {
  timezone: string
  tables: { id: number; name: string; capacity: number }[]
  reservations: { id: number; guest_name: string; party_size: number; starts_at: string; ends_at: string; dining_table_id: number; status: string }[]
}

export default function ReservationsPanel({ token, canSeat, onSeated }: {
  token: string; canSeat: boolean; onSeated: (tableId: number, pin: string) => void
}) {
  const [bookings, setBookings] = useState<Bookings>()
  const [message, setMessage] = useState('')
  const [busy, setBusy] = useState(false)
  const refresh = useCallback(async () => {
    setBookings(await api<Bookings>('/staff/reservations', token, undefined, AbortSignal.timeout(8000)))
  }, [token])
  useEffect(() => {
    void Promise.resolve().then(refresh).catch((error: unknown) => setMessage(errorMessage(error)))
  }, [refresh])

  async function run(task: () => Promise<string>) {
    setBusy(true)
    setMessage('')
    try {
      setMessage(await task())
      await refresh()
    } catch (error) { setMessage(errorMessage(error)) }
    finally { setBusy(false) }
  }

  const clock = new Intl.DateTimeFormat('en-PK', { timeZone: bookings?.timezone, dateStyle: 'medium', timeStyle: 'short' })
  return <section>
    {message && <p className="notice" role="status">{message}</p>}
    <form className="panel" onSubmit={(event) => {
      event.preventDefault()
      const form = event.currentTarget
      const fields = new FormData(form)
      void run(async () => {
        await api('/staff/reservations', token, Object.fromEntries(fields), AbortSignal.timeout(8000))
        form.reset()
        return 'Reservation booked.'
      })
    }}>
      <h2>New reservation</h2>
      {bookings && <p>Restaurant time zone {bookings.timezone}</p>}
      <label>Guest name<input name="guest_name" required maxLength={120} /></label>
      <label>Party size<input name="party_size" required type="number" min={1} max={100} defaultValue={2} /></label>
      <label>Table<select aria-label="Reservation table" name="dining_table_id" required>
        <option value="">Select table</option>
        {bookings?.tables.map((table) => <option key={table.id} value={table.id}>{table.name} · {table.capacity} seats</option>)}
      </select></label>
      <label>Start time<input name="starts_at" required type="datetime-local" /></label>
      <label>End time<input name="ends_at" required type="datetime-local" /></label>
      <button className="primary" disabled={busy || !bookings}>Book table</button>
    </form>
    <div className="staff-cards">{bookings?.reservations.map((booking) => <article key={booking.id}>
      <h2>{booking.guest_name}</h2>
      <p>{bookings.tables.find((table) => table.id === booking.dining_table_id)?.name} · {booking.party_size} guests · {booking.status}</p>
      <p>{clock.formatRange(new Date(booking.starts_at), new Date(booking.ends_at))}</p>
      {booking.status === 'booked' && <div className="staff-actions">
        {canSeat && <button disabled={busy} onClick={() => void run(async () => {
          const opened = await api<{ pin: string }>(`/staff/reservations/${booking.id}/seat`, token, {}, AbortSignal.timeout(8000))
          onSeated(booking.dining_table_id, opened.pin)
          return `Reservation seated · Guest PIN ${opened.pin}`
        })}>Seat reservation</button>}
        <button disabled={busy} onClick={() => {
          if (window.confirm(`Cancel the reservation for ${booking.guest_name}?`)) void run(async () => {
            await api(`/staff/reservations/${booking.id}/cancel`, token, {}, AbortSignal.timeout(8000))
            return 'Reservation cancelled.'
          })
        }}>Cancel reservation</button>
      </div>}
    </article>)}</div>
  </section>
}
