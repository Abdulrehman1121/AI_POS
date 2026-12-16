import { useCallback, useEffect, useState } from 'react'
import { ArrowUpRight, BarChart3, Bell, ChefHat, ClipboardList, LayoutGrid, LogOut, MessageSquare, Monitor, Package, Users, Wallet } from 'lucide-react'
import { api, ApiError, errorMessage, money } from './api'
import { InvoicePanel, RegistersPanel, type Invoice, type RegisterData } from './billing'
import type { Order, Product } from './offline/guestStore'
import OperationsReport from './OperationsReport'
import './App.css'

type User = { name: string; email: string }
type Auth = { token: string; user: User; permissions: string[]; restaurant?: { name: string; currency: string } }
type StaffOrder = Order & {
  dining_table_id: number | null
  channel: string
  table: { name: string } | null
  invoices: Invoice[]
}
type Table = { id: number; name: string; public_id: string; occupancy: string; order_state: string; payment_state: string; capacity: number; qr_revoked: boolean }
type ServiceCall = { id: number; type: string; dining_table_id: number }
type Code = { image: string; url: string }
type Dialog = { title: string; code: Code } | null
type Page = 'Orders' | 'POS' | 'Tables' | 'Kitchen' | 'Service' | 'Registers' | 'Waiting list' | 'Feedback' | 'Sales' | 'Stock'
type WaitEntry = { id: number; queue_number: string; guest_name: string; adults: number; children: number }
type Feedback = { id: number; overall: number; comments: string | null; created_at: string }
type StaffData = { orders: StaffOrder[]; products: Product[]; tables: Table[]; requests: ServiceCall[]; registers: RegisterData; queue: WaitEntry[]; feedback: Feedback[] }
const empty: StaffData = { orders: [], products: [], tables: [], requests: [], registers: { registers: [], sessions: [] }, queue: [], feedback: [] }

const navigation = [
  { page: 'Orders', icon: ClipboardList, permission: 'orders.view' },
  { page: 'POS', icon: Monitor, permission: 'orders.create' },
  { page: 'Tables', icon: LayoutGrid, permission: 'tables.session' },
  { page: 'Kitchen', icon: ChefHat, permission: 'kitchen.view' },
  { page: 'Service', icon: Bell, permission: 'service.manage' },
  { page: 'Waiting list', icon: Users, permission: 'waitlist.manage' },
  { page: 'Registers', icon: Wallet, permission: 'payments.record' },
  { page: 'Sales', icon: BarChart3, permission: 'reports.view' },
  { page: 'Stock', icon: Package, permission: 'inventory.manage' },
  { page: 'Feedback', icon: MessageSquare, permission: 'feedback.manage' },
] as const

function Login({ onLogin }: { onLogin: (auth: Auth) => void }) {
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  return <main className="staff-login">
    <div className="staff-login-intro">
      <span className="staff-logo"><img src="/trifold.svg" alt="" /> Trifold</span>
      <h1>Restaurant<br />operations</h1>
    </div>
    <div className="staff-login-body">
      <form className="staff-login-form" onSubmit={(event) => {
        event.preventDefault()
        const form = new FormData(event.currentTarget)
        setBusy(true)
        setError('')
        void api<Auth>('/login', '', { email: form.get('email'), password: form.get('password') })
          .then(onLogin).catch((problem: unknown) => setError(errorMessage(problem))).finally(() => setBusy(false))
      }}>
        <h2>Staff sign in</h2>
        <label>Email<input name="email" type="email" required autoComplete="username" /></label>
        <label>Password<input name="password" type="password" required autoComplete="current-password" /></label>
        {error && <p role="alert">{error}</p>}
        <button className="primary" disabled={busy}>Continue <ArrowUpRight size={17} aria-hidden="true" /></button>
      </form>
    </div>
  </main>
}

export default function StaffWorkspace() {
  const [auth, setAuth] = useState<Auth | null>(null)
  return auth ? <Workspace auth={auth} onLogout={() => setAuth(null)} /> : <Login onLogin={setAuth} />
}

function Workspace({ auth, onLogout }: { auth: Auth; onLogout: () => void }) {
  const { token } = auth
  const currency = auth.restaurant?.currency ?? 'PKR'
  const allowed = navigation.filter((item) => auth.permissions.includes(item.permission))
  const [page, setPage] = useState<Page>(allowed[0]?.page ?? 'Orders')
  const [data, setData] = useState(empty)
  const [notice, setNotice] = useState('')
  const [stale, setStale] = useState(false)
  const [busy, setBusy] = useState(false)
  const [invoiceId, setInvoiceId] = useState<number>()
  const [dialog, setDialog] = useState<Dialog>(null)
  const [tablePins, setTablePins] = useState<Record<number, string>>({})
  const [search, setSearch] = useState('')
  const [cart, setCart] = useState<Record<number, number>>({})
  const [posKey, setPosKey] = useState('')
  const [filter, setFilter] = useState('All')
  const can = (permission: string) => auth.permissions.includes(permission)

  const refresh = useCallback(async () => {
    const has = (permission: string) => auth.permissions.includes(permission)
    const signal = AbortSignal.timeout(6000)
    try {
      const [orders, tables, products, requests, registers, queue, feedback] = await Promise.all([
        has('orders.view') ? api<StaffOrder[]>('/staff/orders', token, undefined, signal) : Promise.resolve(empty.orders),
        has('tables.session') ? api<Table[]>('/staff/tables', token, undefined, signal) : Promise.resolve(empty.tables),
        has('orders.create') ? api<Product[]>('/staff/menu', token, undefined, signal) : Promise.resolve(empty.products),
        has('service.manage') ? api<ServiceCall[]>('/staff/service', token, undefined, signal) : Promise.resolve(empty.requests),
        has('payments.record') ? api<RegisterData>('/staff/registers', token, undefined, signal) : Promise.resolve(empty.registers),
        has('waitlist.manage') ? api<WaitEntry[]>('/staff/waitlist', token, undefined, signal) : Promise.resolve(empty.queue),
        has('feedback.manage') ? api<Feedback[]>('/staff/feedback', token, undefined, signal) : Promise.resolve(empty.feedback),
      ])
      setData({ orders, tables, products, requests, registers, queue, feedback })
      setStale(false)
    } catch (error) {
      setStale(true)
      if (error instanceof ApiError && error.status === 401) onLogout()
    }
  }, [auth.permissions, onLogout, token])

  useEffect(() => {
    void Promise.resolve().then(refresh)
    const timer = window.setInterval(() => void refresh(), 6000)
    return () => window.clearInterval(timer)
  }, [refresh])

  async function run(action: () => Promise<void>, confirmation?: string) {
    setBusy(true)
    setNotice('')
    try {
      await action()
      if (confirmation) setNotice(confirmation)
      await refresh()
    } catch (error) {
      setNotice(errorMessage(error))
    } finally {
      setBusy(false)
    }
  }

  const active = data.orders.filter((order) => !['completed', 'cancelled'].includes(order.status))
  const orderList = (page === 'Kitchen' ? active : data.orders).filter((order) => {
    if (filter === 'Active' && ['completed', 'cancelled'].includes(order.status)) return false
    if (filter === 'Complete' && order.status !== 'completed') return false
    const query = search.trim().toLowerCase()
    return !query || `${order.number} ${order.table?.name ?? ''} ${order.status}`.toLowerCase().includes(query)
  })

  const cartLines = Object.entries(cart).filter(([, qty]) => qty > 0).map(([id, qty]) => ({ product_id: Number(id), qty }))
  const posTotal = cartLines.reduce((total, line) => total + (data.products.find((product) => product.id === line.product_id)?.price_minor ?? 0) * line.qty, 0)
  const change = (id: number, delta: number) => {
    if (posKey) return
    setCart((current) => ({ ...current, [id]: Math.max(0, Math.min(50, (current[id] ?? 0) + delta)) }))
  }

  return <div className="staff-shell">
    <aside className="staff-sidebar">
      <div className="staff-logo"><img src="/trifold.svg" alt="" /> Trifold</div>
      <div className="site-name"><span className="site-avatar">{(auth.restaurant?.name ?? 'Restaurant').slice(0, 1)}</span>
        <div><strong>{auth.restaurant?.name ?? 'Restaurant'}</strong><small>Staff workspace</small></div>
      </div>
      <nav aria-label="Workspace">
        {allowed.map(({ page: name, icon: Icon }) => (
          <button key={name} aria-current={page === name ? 'page' : undefined} onClick={() => {
            setPage(name); setFilter('All'); setSearch(''); setNotice('')
          }}><Icon size={18} aria-hidden="true" />{name}</button>
        ))}
      </nav>
      <footer className="staff-profile"><div><strong>{auth.user.name}</strong><small>{auth.user.email}</small></div>
        <button aria-label="Sign out" title="Sign out" onClick={() => void run(async () => {
          await api('/logout', token, {})
          onLogout()
        })}><LogOut size={17} aria-hidden="true" /></button>
      </footer>
    </aside>
    <main className="staff-main">
      <div className="staff-top"><span>Workspace <span aria-hidden="true">/</span> {page}</span>
        <button onClick={() => void refresh()} className={stale ? 'staff-sync stale' : 'staff-sync'}>{stale ? 'Reconnect' : 'Refresh'}</button>
      </div>
      <div className="staff-heading"><h1>{page === 'POS' ? 'Point of sale' : page === 'Kitchen' ? 'Kitchen display' : page}</h1></div>
      {notice && <div className="notice" role="status">{notice}</div>}
      {stale && <p role="status">Connection interrupted. Displayed information may be out of date.</p>}
      {!allowed.length && <p>This staff account has no access to the available workspaces.</p>}
      {(page === 'Orders' || page === 'Kitchen') && can('orders.view') && <>
        {page === 'Orders' && <div className="staff-summary">
          <div><span>Active orders</span><strong>{active.length}</strong></div>
          <div><span>In preparation</span><strong>{active.filter((order) => order.items.some((item) => item.status === 'preparing')).length}</strong></div>
          <div><span>Ready to serve</span><strong>{active.filter((order) => order.items.some((item) => item.status === 'ready')).length}</strong></div>
        </div>}
        <div className="staff-toolbar">
          <input aria-label="Search orders" placeholder="Search order number, table or status" value={search} onChange={(event) => setSearch(event.target.value)} />
          {page === 'Orders' && <select aria-label="Filter orders" value={filter} onChange={(event) => setFilter(event.target.value)}>
            <option>All</option><option>Active</option><option>Complete</option>
          </select>}
        </div>
        <div className="staff-cards">
          {orderList.map((order) => {
            const billable = can('payments.record') && !['cancelled', 'held'].includes(order.status) && page === 'Orders'
            return <article key={order.id} className="staff-order">
              <div className="staff-card-head"><h2>{order.table?.name ?? 'Counter'}</h2><span className={`status-pill ${order.status}`}>{order.status}</span></div>
              <small className="order-number">{order.number} · {order.channel.toUpperCase()}</small>
              <div className="ticket-items">{order.items.map((item) => {
                const next = item.status === 'pending' || item.status === 'accepted' ? 'preparing' :
                  item.status === 'preparing' ? 'ready' : item.status === 'ready' ? 'served' : undefined
                return <div className="ticket-item" key={item.id}>
                  <span>{item.qty} × {item.name_snapshot}<small>{item.status}</small></span>
                  {next && page === 'Kitchen' && can(next === 'served' ? 'orders.serve' : 'kitchen.update') &&
                    <button disabled={busy || stale} onClick={() => void run(async () => {
                      await api(`/staff/orders/${order.id}/transition`, token, { status: next, item_ids: [item.id] })
                    })}>{next === 'preparing' ? 'Start' : next === 'ready' ? 'Mark ready' : 'Mark served'}</button>}
                  {next === 'served' && page === 'Orders' && can('orders.serve') &&
                    <button disabled={busy || stale} onClick={() => void run(async () => {
                      await api(`/staff/orders/${order.id}/transition`, token, { status: 'served', item_ids: [item.id] })
                    })}>Mark served</button>}
                </div>
              })}</div>
              {page === 'Orders' && <div className="staff-order-total"><span>Order total</span><strong>{money(order.total_minor, currency)}</strong></div>}
              {billable && <div className="staff-actions">
                {order.invoices.map((invoice) => <button key={invoice.id} onClick={() => setInvoiceId(invoice.id)}>{invoice.party_label} · {invoice.status}</button>)}
                {!order.invoices.length && <>
                  <button disabled={busy || stale} onClick={() => void run(async () => {
                    const invoice = await api<Invoice>(`/staff/orders/${order.id}/invoice`, token, {})
                    setInvoiceId(invoice.id)
                  })}>Open invoice</button>
                  <form className="split-form" onSubmit={(event) => {
                    event.preventDefault()
                    const guests = Number(new FormData(event.currentTarget).get('guests'))
                    void run(async () => {
                      await api(`/staff/orders/${order.id}/split`, token, { guests })
                    }, 'Equal invoices created.')
                  }}>
                    <input name="guests" aria-label={`Split guests for ${order.number}`} type="number" min="2" max="12" required defaultValue="2" />
                    <button disabled={busy || stale}>Split equally</button>
                  </form>
                </>}
              </div>}
            </article>
          })}
        </div>
        {!orderList.length && <div className="staff-empty"><ClipboardList size={24} aria-hidden="true" /><h2>No orders to show</h2></div>}
      </>}
      {page === 'POS' && <div className="workspace">
        <section aria-label="Products"><input aria-label="Search dishes" placeholder="Search dishes" value={search} onChange={(event) => setSearch(event.target.value)} />
        <div className="staff-cards">{data.products.filter((product) => product.name.toLowerCase().includes(search.toLowerCase())).map((product) => <article key={product.id}>
          <small>{product.category?.name}</small><h2>{product.name}</h2><p>{money(product.price_minor, currency)}</p>
          <button disabled={!!posKey} onClick={() => change(product.id, 1)}>Add dish</button>
        </article>)}</div></section>
        <aside className="panel"><h2>Counter order</h2>
          {cartLines.map((line) => <div className="line" key={line.product_id}><span>{data.products.find((product) => product.id === line.product_id)?.name}</span>
            <button disabled={!!posKey} onClick={() => change(line.product_id, -1)}>−</button>{line.qty}
            <button disabled={!!posKey} onClick={() => change(line.product_id, 1)}>+</button></div>)}
          <h3>Estimated subtotal {money(posTotal, currency)}</h3>
          <button className="primary" disabled={!cartLines.length || busy || stale} onClick={() => void run(async () => {
            const key = posKey || crypto.randomUUID()
            setPosKey(key)
            try {
              const response = await api<{ order: Order }>('/staff/orders', token, { lines: cartLines, idempotency_key: key }, AbortSignal.timeout(8000))
              setNotice(`Order received · ${response.order.number}`)
              setCart({})
              setPosKey('')
            } catch (error) {
              if (error instanceof ApiError && error.status === 422) setPosKey('')
              throw error
            }
          })}>{posKey ? 'Retry submission' : 'Submit order'}</button>
        </aside>
      </div>}
      {page === 'Tables' && <div className="staff-cards">{data.tables.map((table) => <article key={table.id}>
        <div className="staff-card-head"><h2>{table.name}</h2><span className={`status-pill ${table.occupancy}`}>{table.occupancy}</span></div>
        <p>{table.capacity} seats</p>
        {table.order_state !== 'none' && <small>Kitchen · {table.order_state}</small>}
        {table.payment_state !== 'none' && <small>Bill · {table.payment_state}</small>}
        {tablePins[table.id] && table.occupancy === 'occupied' && <p className="table-pin">Guest PIN <strong>{tablePins[table.id]}</strong></p>}
        <div className="staff-actions">
          {!table.qr_revoked && <a className="staff-link" href={`/?table=${encodeURIComponent(table.public_id)}`} target="_blank" rel="noreferrer">Customer menu <ArrowUpRight size={15} aria-hidden="true" /></a>}
          {!table.qr_revoked && <button disabled={busy} onClick={() => void run(async () => {
            const code = await api<Code>(`/staff/tables/${table.id}/qr`, token)
            setDialog({ title: table.name, code })
          })}>Show QR</button>}
        </div>
        {table.occupancy === 'available' && <form className="split-form" onSubmit={(event) => {
          event.preventDefault()
          const guests = Number(new FormData(event.currentTarget).get('guests'))
          void run(async () => {
            const opened = await api<{ pin: string }>(`/staff/tables/${table.id}/open`, token, { guests })
            setTablePins((pins) => ({ ...pins, [table.id]: opened.pin }))
          })
        }}>
          <input aria-label={`Guests for ${table.name}`} name="guests" type="number" min="1" max="100" required defaultValue="4" />
          <button disabled={busy || stale}>Open table</button>
        </form>}
        {table.occupancy === 'occupied' && <button disabled={busy || stale} onClick={() => void run(async () => {
          await api(`/staff/tables/${table.id}/close`, token, {})
        }, 'Table session closed. Cleaning is due.')}>Close session</button>}
        {table.occupancy === 'cleaning' && <button disabled={busy || stale} onClick={() => void run(async () => {
          await api(`/staff/tables/${table.id}/available`, token, {})
        }, 'Table is available.')}>Finish cleaning</button>}
      </article>)}</div>}
      {page === 'Service' && <div className="staff-cards">
        {data.requests.map((request) => <article key={request.id}>
          <h2>{request.type}</h2><p>{data.tables.find((table) => table.id === request.dining_table_id)?.name ?? `Table #${request.dining_table_id}`}</p>
          <button disabled={busy || stale} onClick={() => void run(async () => {
            await api(`/staff/service/${request.id}/complete`, token, {})
          }, 'Request completed.')}>Complete</button>
        </article>)}
        {!data.requests.length && <div className="staff-empty"><Bell size={24} aria-hidden="true" /><h2>No open service requests</h2></div>}
      </div>}
      {page === 'Waiting list' && <>
        <form className="panel waitlist-form" onSubmit={(event) => {
          event.preventDefault()
          const form = event.currentTarget
          const values = new FormData(form)
          void run(async () => {
            await api('/staff/waitlist', token, { guest_name: values.get('guest_name'), adults: Number(values.get('adults')) })
            form.reset()
          }, 'Party added to the waiting list.')
        }}>
          <label>Party name<input name="guest_name" required maxLength={120} /></label>
          <label>Guests<input name="adults" type="number" min="1" max="100" defaultValue="2" required /></label>
          <button className="primary" disabled={busy || stale}>Add party</button>
        </form>
        <div className="staff-cards">
          {data.queue.map((entry) => {
            const available = data.tables.filter((table) => table.occupancy === 'available' && table.capacity >= entry.adults + entry.children)
            return <article key={entry.id}>
              <small className="order-number">{entry.queue_number} · {entry.adults + entry.children} guests</small>
              <h2>{entry.guest_name}</h2>
              <form className="staff-actions" onSubmit={(event) => {
                event.preventDefault()
                const tableId = Number(new FormData(event.currentTarget).get('table_id'))
                void run(async () => {
                  const seated = await api<{ pin: string }>(`/staff/waitlist/${entry.id}/seat`, token, { table_id: tableId })
                  setTablePins((pins) => ({ ...pins, [tableId]: seated.pin }))
                  setNotice(`${entry.guest_name} seated · Guest PIN ${seated.pin}`)
                })
              }}>
                <select aria-label={`Table for ${entry.guest_name}`} name="table_id" required defaultValue="">
                  <option disabled value="">Select a table</option>
                  {available.map((table) => <option key={table.id} value={table.id}>{table.name}</option>)}
                </select>
                <button disabled={busy || stale || !available.length}>Seat party</button>
              </form>
              <button disabled={busy || stale} onClick={() => void run(async () => {
                await api(`/staff/waitlist/${entry.id}/remove`, token, {})
              }, 'Party removed from the waiting list.')}>Remove</button>
            </article>
          })}
          {!data.queue.length && <div className="staff-empty"><Users size={24} aria-hidden="true" /><h2>No parties waiting</h2></div>}
        </div>
      </>}
      {page === 'Feedback' && <div className="staff-cards">
        {data.feedback.map((item) => <article key={item.id}>
          <small>{new Date(item.created_at).toLocaleString()}</small><h2>{item.overall} / 5</h2>
          {item.comments && <p>{item.comments}</p>}
        </article>)}
        {!data.feedback.length && <div className="staff-empty"><MessageSquare size={24} aria-hidden="true" /><h2>No feedback yet</h2></div>}
      </div>}
      {(page === 'Sales' || page === 'Stock') && <OperationsReport key={page} page={page} token={token} currency={currency} />}
      {page === 'Registers' && <RegistersPanel data={data.registers} token={token} currency={currency} disabled={busy || stale} run={run} />}
    </main>
    {invoiceId !== undefined && <InvoicePanel id={invoiceId} token={token} currency={currency} canVerify={can('payments.verify')}
      restaurant={auth.restaurant?.name ?? 'Restaurant'} onClose={() => setInvoiceId(undefined)} onUpdate={refresh} />}
    {dialog && <dialog className="staff-dialog" aria-label="Table QR code" ref={(element) => { if (element && !element.open) element.showModal() }}
      onClose={() => setDialog(null)}>
      <div className="staff-card-head"><h2>{dialog.title} QR</h2><button onClick={() => setDialog(null)}>Close</button></div>
      <img className="table-code" src={dialog.code.image} alt={`Ordering QR code for ${dialog.title}`} />
      <p><a href={dialog.code.url}>{dialog.code.url}</a></p>
      <a className="staff-link" href={dialog.code.image} download={`${dialog.title}-menu-qr.svg`}>Download QR code</a>
    </dialog>}
  </div>
}
