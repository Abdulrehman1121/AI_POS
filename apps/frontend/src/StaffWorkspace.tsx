import KitchenTiming from './KitchenTiming'
import AttendancePanel from './AttendancePanel'
import { useCallback, useEffect, useRef, useState } from 'react'
import { ArrowUpRight, BarChart3, Bell, BellRing, CalendarClock, ChefHat, Contact, ClipboardList, LayoutGrid, LogOut, MessageSquare, Map, Monitor, Package, Printer, Receipt, Shield, TicketPercent, Truck, Users, Utensils, Wallet } from 'lucide-react'
import { api, ApiError, errorMessage, money } from './api'
import { InvoicePanel, RegistersPanel, type Invoice, type RegisterData } from './billing'
import type { Draft, Order, OrderLine, Product } from './offline/guestStore'
import ItemOptions from './ItemOptions'
import { itemPrice } from './offline/itemPrice'
import MenuEditor from './MenuEditor'
import OperationsReport from './OperationsReport'
import PurchasingPanel from './PurchasingPanel'
import StaffTeam from './StaffTeam'
import FloorPlan from './FloorPlan'
import ReservationsPanel from './ReservationsPanel'
import PrinterPanel from './PrinterPanel'
import BranchAlerts from './BranchAlerts'
import CommercialWorkspace from './CommercialWorkspace'
import DispatchDesk, { type DeliveryOptions } from './DispatchDesk'
import './App.css'

type User = { name: string; email: string }
type Auth = { token: string; user: User; permissions: string[]; restaurant?: { name: string; currency: string } }
type Fulfillment = { channel: 'pickup' | 'delivery'; name: string; phone?: string; address?: string; zone_id?: number; expected_fee_minor?: number }
type StaffOrder = Order & {
  dining_table_id: number | null
  channel: string
  table: { name: string } | null
  invoices: Invoice[]
}
type Table = { id: number; name: string; public_id: string; occupancy: string; order_state: string; payment_state: string; capacity: number; qr_revoked: boolean; active_session_id: number | null }
type ServiceCall = { id: number; type: string; dining_table_id: number }
type Code = { image: string; url: string }
type Dialog = { title: string; code: Code } | null
type Page = 'Orders' | 'POS' | 'Tables' | 'Kitchen' | 'Service' | 'Registers' | 'Waiting list' | 'Feedback' | 'Sales' | 'Stock' | 'Edit menu' | 'Purchases' | 'Team' | 'Floor plan' | 'Reservations' | 'Notifications' | 'Printers' | 'Customers' | 'Expenses' | 'Promotions' | 'Dispatch' | 'Attendance'
type WaitEntry = { id: number; queue_number: string; guest_name: string; adults: number; children: number }
type Feedback = { id: number; overall: number; comments: string | null; created_at: string }
type StaffData = { orders: StaffOrder[]; products: Product[]; tables: Table[]; requests: ServiceCall[]; registers: RegisterData; queue: WaitEntry[]; feedback: Feedback[] }
const empty: StaffData = { orders: [], products: [], tables: [], requests: [], registers: { registers: [], sessions: [], reviews: [] }, queue: [], feedback: [] }

const navigation = [
  { page: 'Orders', icon: ClipboardList, permission: 'orders.view' },
  { page: 'POS', icon: Monitor, permission: 'orders.create' },
  { page: 'Tables', icon: LayoutGrid, permission: 'tables.session' },
  { page: 'Kitchen', icon: ChefHat, permission: 'kitchen.view' },
  { page: 'Notifications', icon: BellRing, permission: 'dashboard.view' },
  { page: 'Service', icon: Bell, permission: 'service.manage' },
  { page: 'Waiting list', icon: Users, permission: 'waitlist.manage' },
  { page: 'Registers', icon: Wallet, permission: 'payments.record' },
  { page: 'Edit menu', icon: Utensils, permission: 'menu.manage' },
  { page: 'Sales', icon: BarChart3, permission: 'reports.view' },
  { page: 'Floor plan', icon: Map, permission: 'tables.manage' },
  { page: 'Reservations', icon: CalendarClock, permission: 'reservations.manage' },
  { page: 'Team', icon: Shield, permission: 'staff.manage' },
  { page: 'Attendance', icon: CalendarClock, permission: 'attendance.self' },
  { page: 'Customers', icon: Contact, permission: 'customers.manage' },
  { page: 'Expenses', icon: Receipt, permission: 'expenses.manage' },
  { page: 'Promotions', icon: TicketPercent, permission: 'promotions.manage' },
  { page: 'Printers', icon: Printer, permission: 'printers.manage' },
  { page: 'Dispatch', icon: Truck, permission: 'delivery.manage' },
  { page: 'Purchases', icon: Truck, permission: 'purchases.manage' },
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
  const allowed = navigation.filter((item) => auth.permissions.includes(item.permission) || ((item.page === 'Expenses' || item.page === 'Purchases') && auth.permissions.includes('expenses.approve')) || (item.page === 'Registers' && auth.permissions.includes('registers.review')))
  const [page, setPage] = useState<Page>(allowed[0]?.page ?? 'Orders')
  const [data, setData] = useState(empty)
  const [notice, setNotice] = useState('')
  const [stale, setStale] = useState(false)
  const [busy, setBusy] = useState(false)
  const [invoiceId, setInvoiceId] = useState<number>()
  const [dialog, setDialog] = useState<Dialog>(null)
  const [tablePins, setTablePins] = useState<Record<number, string>>({})
  const [search, setSearch] = useState('')
  const [cart, setCart] = useState<Draft>({})
  const [posCustomer, setPosCustomer] = useState<{ public_id: string; name: string }>()
  const [posAttempt, setPosAttempt] = useState<{ lines: OrderLine[]; key: string; coupon?: string; fulfillment?: Fulfillment; customerPublicId?: string }>()
  const [coupon, setCoupon] = useState('')
  const [dispatchOptions, setDispatchOptions] = useState<DeliveryOptions>()
  const [fulfillment, setFulfillment] = useState<'pos' | 'pickup' | 'delivery'>('pos')
  const [dispatchName, setDispatchName] = useState('')
  const [dispatchPhone, setDispatchPhone] = useState('')
  const [dispatchAddress, setDispatchAddress] = useState('')
  const [dispatchZone, setDispatchZone] = useState<number>()
  useEffect(() => {
    if (page !== 'POS') return
    const request = new AbortController()
    void api<DeliveryOptions>('/staff/delivery/options', token, undefined, request.signal)
      .then(setDispatchOptions).catch((error: unknown) => { if (!request.signal.aborted) setNotice(errorMessage(error)) })
    return () => request.abort()
  }, [page, token])
  const [filter, setFilter] = useState('All')
  const can = (permission: string) => auth.permissions.includes(permission)

  const [station, setStation] = useState('')
  const [stations, setStations] = useState<{ id: number; name: string }[]>([])
  useEffect(() => {
    if (page !== 'Kitchen') return
    const request = new AbortController()
    void api<{ id: number; name: string }[]>('/staff/kitchen/stations', token, undefined, request.signal)
      .then(setStations).catch((error: unknown) => { if (!request.signal.aborted) setNotice(errorMessage(error)) })
    return () => request.abort()
  }, [page, token])

  const tableTransfer = useRef<{ source: number; destination: number; session: number; request: string } | undefined>(undefined)
  const refreshNumber = useRef(0)
  const refresh = useCallback(async () => {
    const version = ++refreshNumber.current
    const has = (permission: string) => auth.permissions.includes(permission)
    const signal = AbortSignal.timeout(6000)
    try {
      const [orders, tables, products, requests, registers, queue, feedback] = await Promise.all([
        has('orders.view') ? api<StaffOrder[]>('/staff/orders', token, undefined, signal) : Promise.resolve(empty.orders),
        has('tables.session') ? api<Table[]>('/staff/tables', token, undefined, signal) : Promise.resolve(empty.tables),
        has('orders.create') ? api<Product[]>('/staff/menu', token, undefined, signal) : Promise.resolve(empty.products),
        has('service.manage') ? api<ServiceCall[]>('/staff/service', token, undefined, signal) : Promise.resolve(empty.requests),
        (has('payments.record') || has('registers.review')) ? api<RegisterData>('/staff/registers', token, undefined, signal) : Promise.resolve(empty.registers),
        has('waitlist.manage') ? api<WaitEntry[]>('/staff/waitlist', token, undefined, signal) : Promise.resolve(empty.queue),
        has('feedback.manage') ? api<Feedback[]>('/staff/feedback', token, undefined, signal) : Promise.resolve(empty.feedback),
      ])
      if (version !== refreshNumber.current) return
      setData({ orders, tables, products, requests, registers, queue, feedback })
      setStale(false)
    } catch (error) {
      if (version !== refreshNumber.current) return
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
    if (page === 'Kitchen' && station && !order.items.some((item) => String(item.station_id) === station)) return false
    if (filter === 'Active' && ['completed', 'cancelled'].includes(order.status)) return false
    if (filter === 'Complete' && order.status !== 'completed') return false
    const query = search.trim().toLowerCase()
    return !query || `${order.number} ${order.table?.name ?? ''} ${order.status}`.toLowerCase().includes(query)
  })

  const cartLines = Object.entries(cart).filter(([, item]) => item.qty > 0).map(([id, item]) => ({
    ...item, product: data.products.find((product) => product.id === Number(id)), product_id: Number(id),
  }))
  const posTotal = cartLines.reduce((total, line) => {
    if (!line.product) return total
    try { return total + itemPrice(line.product, line) * line.qty }
    catch { return total + line.product.price_minor * line.qty }
  }, 0)
  const change = (id: number, delta: number) => {
    if (posAttempt) return
    setCart((current) => ({ ...current, [id]: { ...current[id], qty: Math.max(0, Math.min(50, (current[id]?.qty ?? 0) + delta)) } }))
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
          {page === 'Kitchen' && <select aria-label="Kitchen station" value={station} onChange={(event) => setStation(event.target.value)}>
            <option value="">All stations</option>
            {stations.map((entry) => <option key={entry.id} value={entry.id}>{entry.name}</option>)}
          </select>}
          {page === 'Orders' && <select aria-label="Filter orders" value={filter} onChange={(event) => setFilter(event.target.value)}>
            <option>All</option><option>Active</option><option>Complete</option>
          </select>}
        </div>
        {page === 'Kitchen' && can('kitchen.view') && <KitchenTiming token={token} station={station} />}
        <div className="staff-cards">
          {orderList.map((order) => {
            const isDispatch = order.channel === 'pickup' || order.channel === 'delivery'
            const billable = can('payments.record') && !['cancelled', 'held'].includes(order.status) && page === 'Orders'
            const canReturnStock = page === 'Orders' && order.status === 'preparing' && !order.invoices.length
              && can('orders.cancel') && can('inventory.manage')
              && order.items.every((item) => ['pending', 'accepted', 'preparing', 'cancelled'].includes(item.status))
            return <article key={order.id} className="staff-order">
              <div className="staff-card-head"><h2>{order.table?.name ?? 'Counter'}</h2><span className={`status-pill ${order.status}`}>{order.status}</span></div>
              <small className="order-number">{order.number} · {order.channel.toUpperCase()}</small>
              <div className="ticket-items">{order.items.filter((item) => page !== 'Kitchen' || !station || String(item.station_id) === station).map((item) => {
                const next = item.status === 'pending' || item.status === 'accepted' ? 'preparing' :
                  item.status === 'preparing' ? 'ready' : item.status === 'ready' && !isDispatch ? 'served' : undefined
                return <div className="ticket-item" key={item.id}>
                  <span>{item.qty} × {item.name_snapshot}<small>{item.status}</small>{item.modifiers?.map((modifier) => <small key={modifier.id}>{modifier.name_snapshot}</small>)}</span>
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
              {canReturnStock && <details><summary>Cancel order and return unused stock</summary>
                <form onSubmit={(event) => {
                  event.preventDefault()
                  const reason = new FormData(event.currentTarget).get('reason')
                  void run(async () => {
                    await api(`/staff/orders/${order.id}/transition`, token, {
                      status: 'cancelled', restore_reason: reason,
                    }, AbortSignal.timeout(8000))
                  }, 'Order cancelled and unused stock returned.')
                }}>
                  <label>Reason for stock return<input name="reason" maxLength={250} required /></label>
                  <button disabled={busy || stale}>Confirm cancellation and stock return</button>
                </form>
              </details>}
              {billable && <div className="staff-actions">
                {order.invoices.map((invoice) => <button key={invoice.id} onClick={() => setInvoiceId(invoice.id)}>{invoice.party_label} · {invoice.status}</button>)}
                {can('payments.refund') && order.invoices.some((invoice) => invoice.status === 'open') &&
                  <button disabled={busy || stale} onClick={() => {
                    const reason = window.prompt('Reason for voiding the unpaid bill')
                    if (reason?.trim()) void run(async () => {
                      await api(`/staff/orders/${order.id}/void-bill`, token, { reason: reason.trim() }, AbortSignal.timeout(8000))
                    }, 'Unpaid bill voided.')
                  }}>Void unpaid bill</button>}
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
          <button disabled={!!posAttempt} onClick={() => change(product.id, 1)}>Add dish</button>
        </article>)}</div></section>
        <aside className="panel"><h2>Counter order</h2>
          {cartLines.map(({ product, ...line }) => <div key={line.product_id}>
            <div className="line"><span>{product?.name ?? 'Unavailable dish'}</span>
              <button disabled={!!posAttempt} onClick={() => change(line.product_id, -1)}>−</button>{line.qty}
              <button disabled={!!posAttempt} onClick={() => change(line.product_id, 1)}>+</button></div>
            {product && <ItemOptions product={product} choice={line} currency={currency} disabled={!!posAttempt}
              onChange={(change) => setCart((current) => ({ ...current, [line.product_id]: { ...current[line.product_id], ...change(current[line.product_id] ?? {}) } }))} />}
          </div>)}
          {dispatchOptions?.enabled && <label>Order channel<select aria-label="Order channel" disabled={!!posAttempt} value={fulfillment}
            onChange={(event) => setFulfillment(event.target.value as 'pos' | 'pickup' | 'delivery')}>
            <option value="pos">Counter</option><option value="pickup">Pickup</option>
            {can('delivery.manage') && <option value="delivery">Delivery</option>}
          </select></label>}
          {fulfillment !== 'pos' && <label>Order contact name<input maxLength={120} disabled={!!posAttempt} value={dispatchName}
            onChange={(event) => setDispatchName(event.target.value)} /></label>}
          {fulfillment === 'delivery' && <>
            <label>Order contact phone<input maxLength={32} type="tel" disabled={!!posAttempt} value={dispatchPhone} onChange={(event) => setDispatchPhone(event.target.value)} /></label>
            <label>Delivery address<input maxLength={250} disabled={!!posAttempt} value={dispatchAddress} onChange={(event) => setDispatchAddress(event.target.value)} /></label>
            <label>Delivery zone<select aria-label="POS delivery zone" disabled={!!posAttempt} value={dispatchZone ?? ''}
              onChange={(event) => setDispatchZone(Number(event.target.value) || undefined)}>
              <option value="">Select zone</option>
              {dispatchOptions?.zones.map((zone) => <option key={zone.id} value={zone.id}>{zone.name} · {money(zone.fee_minor, currency)}</option>)}
            </select></label>
          </>}
          <details>
            <summary>Link a customer</summary>
            {posCustomer ? <div className="staff-actions">
              <p>Customer: {posCustomer.name}</p>
              <button type="button" disabled={!!posAttempt || busy} onClick={() => setPosCustomer(undefined)}>Remove customer</button>
            </div> : <form onSubmit={(event) => {
              event.preventDefault()
              const contact = new FormData(event.currentTarget).get('contact')
              void run(async () => {
                setPosCustomer(await api<{ public_id: string; name: string }>('/staff/pos/customer-lookup', token, { contact }, AbortSignal.timeout(8000)))
              }, 'Customer linked.')
            }}>
              <label>Customer phone or email<input name="contact" type="text" minLength={5} maxLength={255} required disabled={!!posAttempt || busy} /></label>
              <button disabled={!!posAttempt || busy || stale}>Find customer</button>
            </form>}
          </details>
          <label>Coupon code<input value={coupon} maxLength={32} disabled={!!posAttempt} onChange={(event) => setCoupon(event.target.value)} /></label>
          <h3>Estimated subtotal {money(posTotal, currency)}</h3>
          <button className="primary" disabled={!cartLines.length || busy || stale} onClick={() => void run(async () => {
            const zone = dispatchOptions?.zones.find((candidate) => candidate.id === dispatchZone)
            if (!posAttempt && fulfillment !== 'pos' && !dispatchName.trim()) throw new Error('Enter the order contact name.')
            if (!posAttempt && fulfillment === 'delivery' && (!zone || !dispatchPhone.trim() || !dispatchAddress.trim())) {
              throw new Error('Enter the delivery zone, phone and address.')
            }
            const details: Fulfillment | undefined = fulfillment === 'pos' ? undefined : {
              channel: fulfillment, name: dispatchName.trim(),
              ...(fulfillment === 'delivery' && zone ? { phone: dispatchPhone.trim(), address: dispatchAddress.trim(),
                zone_id: zone.id, expected_fee_minor: zone.fee_minor } : {}),
            }
            const submission = posAttempt ?? {
              key: crypto.randomUUID(),
              coupon: coupon.trim() || undefined,
              customerPublicId: posCustomer?.public_id,
              fulfillment: details,
              lines: cartLines.map(({ product, ...line }) => {
                if (!product) throw new Error('Remove unavailable dishes before submitting.')
                return { ...line, expected_unit_price_minor: itemPrice(product, line) }
              }),
            }
            setPosAttempt(submission)
            try {
              const response = await api<{ order: Order & { pickup_token?: string } }>('/staff/orders', token, {
                lines: submission.lines, idempotency_key: submission.key, coupon: submission.coupon, fulfillment: submission.fulfillment,
                customer_public_id: submission.customerPublicId,
              }, AbortSignal.timeout(8000))
              setNotice(`Order received · ${response.order.number}${response.order.pickup_token ? ` · Pickup code ${response.order.pickup_token}` : ''}`)
              setCart({})
              setFulfillment('pos')
              setDispatchName('')
              setDispatchPhone('')
              setDispatchAddress('')
              setDispatchZone(undefined)
              setCoupon('')
              setPosCustomer(undefined)
              setPosAttempt(undefined)
            } catch (error) {
              if (error instanceof ApiError && error.status === 422) setPosAttempt(undefined)
              throw error
            }
          })}>{posAttempt ? 'Retry submission' : 'Submit order'}</button>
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
          {table.occupancy === 'occupied' && <button disabled={busy || stale} onClick={() => {
            if (window.confirm('Renew guest access and replace the current join PIN?')) void run(async () => {
              const renewed = await api<{ pin: string }>(`/staff/tables/${table.id}/renew-access`, token, {}, AbortSignal.timeout(8000))
              setTablePins((current) => ({ ...current, [table.id]: renewed.pin }))
            }, 'Guest access renewed.')
          }}>Renew guest access</button>}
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
        {table.occupancy === 'occupied' && table.active_session_id !== null && <form className="split-form" onSubmit={(event) => {
          event.preventDefault()
          const destination = Number(new FormData(event.currentTarget).get('destination'))
          const session = table.active_session_id
          if (!session) return
          const previous = tableTransfer.current
          const request = previous?.source === table.id && previous.destination === destination && previous.session === session
            ? previous.request : crypto.randomUUID()
          tableTransfer.current = { source: table.id, destination, session, request }
          void run(async () => {
            await api(`/staff/tables/${table.id}/transfer`, token, {
              destination_id: destination, session_id: session, idempotency_key: request,
            }, AbortSignal.timeout(8000))
            tableTransfer.current = undefined
            setTablePins((current) => {
              if (!current[table.id]) return current
              const next = { ...current, [destination]: current[table.id] }
              delete next[table.id]
              return next
            })
          }, 'Party transferred.')
        }}>
          <select aria-label={`Transfer destination for ${table.name}`} name="destination" required defaultValue="">
            <option value="">Select a destination table</option>
            {data.tables.filter((entry) => entry.occupancy === 'available' && !entry.qr_revoked).map((entry) =>
              <option key={entry.id} value={entry.id}>{entry.name} · {entry.capacity} seats</option>)}
          </select>
          <button disabled={busy || stale}>Transfer party</button>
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
      {(['Customers', 'Expenses', 'Promotions'] as const).map((name) => page === name &&
        <CommercialWorkspace key={name} page={name} token={token} currency={currency}
          canDraftExpense={can('expenses.manage')} canDecideExpense={can('expenses.approve')} canExportCustomer={can('backups.manage')} />)}
      {page === 'Dispatch' && <DispatchDesk token={token} currency={currency} canConfigure={can('settings.manage')} />}
      {page === 'Printers' && <PrinterPanel token={token} canConfigure={can('settings.manage')} />}
      {page === 'Notifications' && <BranchAlerts token={token} />}
      {page === 'Floor plan' && <FloorPlan token={token} onSaved={refresh} />}
      {page === 'Reservations' && <ReservationsPanel token={token} canSeat={can('tables.session')} onSeated={(tableId, pin) => {
        setTablePins((current) => ({ ...current, [tableId]: pin }))
        void refresh()
      }} />}
      {page === 'Team' && <StaffTeam token={token} />}
      {page === 'Attendance' && <AttendancePanel token={token} canManage={can('staff.manage')} />}
      {page === 'Purchases' && <PurchasingPanel token={token} currency={currency} canPurchase={can('purchases.manage')} canPay={can('expenses.approve')} />}
      {page === 'Edit menu' && <MenuEditor token={token} currency={currency} onSaved={refresh} />}
      {(page === 'Sales' || page === 'Stock') && <OperationsReport key={page} page={page} token={token} currency={currency} canExportRestaurant={can('backups.manage')} />}
      {page === 'Registers' && <RegistersPanel data={data.registers} canRecord={can('payments.record')} token={token} currency={currency} disabled={busy || stale} run={run} />}
    </main>
    {invoiceId !== undefined && <InvoicePanel id={invoiceId} token={token} currency={currency} canVerify={can('payments.verify')} canRefund={can('payments.refund')} canPrint={can('printers.manage')}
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
