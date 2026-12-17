import { useEffect, useState } from 'react'
import { api, downloadFile, errorMessage, money } from './api'
import StockLots, { type StockBalance } from './StockLots'

type SalesReport = {
  date: string
  timezone: string
  net_sales_minor: number
  tax_minor: number
  service_minor: number
  delivery_minor: number
  verified_payments_minor: number
  verified_payment_count: number
  recorded_recipe_cost_minor: number
  movements_without_cost: number
  approved_expenses_minor: number
  online_advisor?: boolean
}

export default function OperationsReport({ page, token, currency, canExportRestaurant }: { page: 'Sales' | 'Stock'; token: string; currency: string; canExportRestaurant: boolean }) {
  const [date, setDate] = useState('')
  const [sales, setSales] = useState<SalesReport>()
  const [balances, setBalances] = useState<StockBalance[]>()
  const [selectedBalance, selectBalance] = useState<StockBalance>()
  const [error, setError] = useState('')
  const [revision, refresh] = useState(0)
  const [advice, setAdvice] = useState<{ source: 'local' | 'groq'; summary: string }>()
  const [asking, setAsking] = useState(false)
  const [exportingRestaurant, setExportingRestaurant] = useState(false)
  const [exporting, setExporting] = useState(false)

  useEffect(() => {
    const signal = new AbortController()
    const options = { signal: AbortSignal.any([signal.signal, AbortSignal.timeout(8000)]) }
    const load = page === 'Sales'
      ? api<SalesReport>(`/staff/reports/sales${date ? `?date=${encodeURIComponent(date)}` : ''}`, token, undefined, options.signal).then(setSales)
      : api<StockBalance[]>('/staff/inventory/balances', token, undefined, options.signal).then(setBalances)
    void load.catch((problem: unknown) => {
      if (!signal.signal.aborted) setError(errorMessage(problem))
    })
    return () => signal.abort()
  }, [date, page, revision, token])

  function reload(newDate = date) {
    setError('')
    setAdvice(undefined)
    setSales(undefined)
    setBalances(undefined)
    setDate(newDate)
    refresh((value) => value + 1)
  }

  if (page === 'Stock') {
    return <>
      <button onClick={() => reload()}>Refresh stock</button>
      {error && <p role="alert">{error}</p>}
      {!error && balances === undefined && <p role="status">Loading stock balances…</p>}
      {balances && balances.length > 0 && <div className="report-table"><table>
        <thead><tr><th scope="col">Ingredient</th><th scope="col">Location</th><th scope="col">Base quantity</th><th scope="col">Reorder level</th><th scope="col">Stock lots</th></tr></thead>
        <tbody>{balances.map((balance) => <tr key={balance.id}>
          <th scope="row">{balance.ingredient}</th><td>{balance.location}</td>
          <td>{balance.quantity_base} {balance.unit}</td><td>{balance.reorder_level} {balance.unit}</td>
          <td><button aria-label={`View lots for ${balance.ingredient} at ${balance.location}`} onClick={() => selectBalance(balance)}>View lots</button></td>
        </tr>)}</tbody>
      </table></div>}
      {balances?.length === 0 && <p>No stock balances have been recorded for this branch.</p>}
      {selectedBalance && <StockLots key={selectedBalance.id} balance={selectedBalance} currency={currency} token={token}
        onSaved={() => reload()} onClose={() => selectBalance(undefined)} />}
    </>
  }

  const totals = sales ? [
    ['Verified payments', money(sales.verified_payments_minor, currency)],
    ['Net sales', money(sales.net_sales_minor, currency)],
    ['Verified payment count', sales.verified_payment_count],
    ['Approved expenses', money(sales.approved_expenses_minor ?? 0, currency)],
    ['Tax', money(sales.tax_minor, currency)],
    ['Service charges', money(sales.service_minor, currency)],
    ['Delivery charges', money(sales.delivery_minor, currency)],
  ] : []

  function ask(online: boolean) {
    setAsking(true)
    setError('')
    void api<{ source: 'local' | 'groq'; summary: string }>('/staff/reports/advice', token, { date: sales?.date, online }, AbortSignal.timeout(8000))
      .then(setAdvice).catch((problem: unknown) => setError(errorMessage(problem))).finally(() => setAsking(false))
  }

  function exportLedger(day: string) {
    setExporting(true)
    setError('')
    void downloadFile(`/staff/reports/ledger.csv?date=${encodeURIComponent(day)}`, token, `branch-ledger-${day}.csv`, AbortSignal.timeout(30_000))
      .catch((problem: unknown) => setError(errorMessage(problem))).finally(() => setExporting(false))
  }

  return <>
    <div className="staff-toolbar report-toolbar">
      <label>Business date<input type="date" disabled={asking} value={date || sales?.date || ''} onChange={(event) => reload(event.target.value)} /></label>
      <button disabled={asking} onClick={() => reload()}>Refresh sales</button>
    </div>
    {error && <p role="alert">{error}</p>}
    {!error && !sales && <p role="status">Loading sales report…</p>}
    {sales && <>
      <p>Ledger activity for {sales.date} · {sales.timezone}</p>
      <p>Recorded recipe stock cost {money(sales.recorded_recipe_cost_minor ?? 0, currency)} · {sales.movements_without_cost ?? 0} stock movements without historical cost</p>
      <div className="staff-actions">
        <button disabled={exporting} onClick={() => exportLedger(sales.date)}>{exporting ? 'Preparing CSV…' : 'Download ledger CSV'}</button>
        {canExportRestaurant && <button disabled={exportingRestaurant} onClick={() => {
          setExportingRestaurant(true)
          setError('')
          void downloadFile('/staff/reports/restaurant-export', token, 'restaurant-data.json', AbortSignal.timeout(60000))
            .catch((problem: unknown) => setError(errorMessage(problem))).finally(() => setExportingRestaurant(false))
        }}>{exportingRestaurant ? 'Preparing restaurant export…' : 'Download restaurant data'}</button>}
        <button disabled={asking} onClick={() => ask(false)}>Summarize business day</button>
        {sales.online_advisor && <button disabled={asking} onClick={() => ask(true)}>Ask online business advisor</button>}
      </div>
      {advice && <p role="status">{advice.source === 'groq' ? 'Online summary · ' : ''}{advice.summary}</p>}
      <div className="staff-summary">{totals.map(([label, value]) => <div key={label}>
        <span>{label}</span><strong>{value}</strong>
      </div>)}</div>
    </>}
  </>
}
