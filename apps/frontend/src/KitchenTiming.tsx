import { useEffect, useState } from 'react'
import { api, errorMessage } from './api'

type Row = {
  station: string; tickets: number; completed: number; cancelled: number
  started_samples: number; ready_samples: number
  average_queue_seconds: number | null; average_turnaround_seconds: number | null
}
type Report = { date: string; timezone: string; stations: Row[] }

function duration(seconds: number | null, samples: number) {
  if (seconds === null) return '—'
  return `${Math.floor(seconds / 60)}m ${seconds % 60}s (${samples})`
}

export default function KitchenTiming({ token, station }: { token: string; station: string }) {
  const [expanded, expand] = useState(false)
  const [day, setDay] = useState('')
  const [report, setReport] = useState<Report>()
  const [error, setError] = useState('')
  const [revision, setRevision] = useState(0)

  useEffect(() => {
    if (!expanded) return
    const request = new AbortController()
    const params = new URLSearchParams()
    if (day) params.set('date', day)
    if (station) params.set('station_id', station)
    void api<Report>(`/staff/reports/kitchen?${params}`, token, undefined, AbortSignal.any([request.signal, AbortSignal.timeout(8000)]))
      .then((result) => { setReport(result); setError('') })
      .catch((problem: unknown) => { if (!request.signal.aborted) setError(errorMessage(problem)) })
    return () => request.abort()
  }, [day, expanded, revision, station, token])

  return <details className="panel" onToggle={(event) => expand(event.currentTarget.open)}>
    <summary>Kitchen timing</summary>
    {expanded && <>
      <div className="staff-toolbar">
        <label>Kitchen report date<input type="date" value={day || report?.date || ''} onChange={(event) => {
          setDay(event.target.value)
          setReport(undefined)
        }} /></label>
        <button type="button" onClick={() => setRevision((current) => current + 1)}>Refresh kitchen timing</button>
      </div>
      {error && <p role="alert">{error}</p>}
      {report && !error && <>
        <p>{report.date} · {report.timezone}. Timing averages show the number of recorded samples.</p>
        <div className="report-table"><table aria-label="Kitchen station timing">
          <thead><tr><th scope="col">Station</th><th scope="col">Tickets</th><th scope="col">Ready or served</th>
            <th scope="col">Cancelled</th><th scope="col">Average wait to start</th><th scope="col">Average time to ready</th></tr></thead>
          <tbody>{report.stations.map((row) => <tr key={row.station}><th scope="row">{row.station}</th>
            <td>{row.tickets}</td><td>{row.completed}</td><td>{row.cancelled}</td>
            <td>{duration(row.average_queue_seconds, row.started_samples)}</td>
            <td>{duration(row.average_turnaround_seconds, row.ready_samples)}</td></tr>)}</tbody>
        </table></div>
      </>}
    </>}
  </details>
}
