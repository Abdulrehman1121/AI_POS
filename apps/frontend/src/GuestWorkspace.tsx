import { useState } from 'react'
import { ArrowRight, Bell, ChefHat, Clock3, Minus, Plus, ShoppingBag, Utensils, Wifi, WifiOff } from 'lucide-react'
import ItemOptions from './ItemOptions'
import { itemPrice } from './offline/itemPrice'
import { money } from './api'
import { recommendMeal } from './offline/meal'
import { useGuestWorkspace } from './offline/useGuestWorkspace'
import './GuestWorkspace.css'

const requestTypes = {
  waiter: 'Call waiter', water: 'Water', tissues: 'Tissues',
  cutlery: 'Cutlery', bill: 'Request bill', assistance: 'Assistance',
}

export default function GuestWorkspace({ qr }: { qr: string }) {
  const workspace = useGuestWorkspace(qr)
  const { menu, draft, device, pending, busy, reachable } = workspace
  const [locale, setLocale] = useState('en')
  const [pin, setPin] = useState('')
  const [search, setSearch] = useState('')
  const [category, setCategory] = useState('')
  const [diners, setDiners] = useState(5)
  const [budget, setBudget] = useState(7000)
  const [suggestion, setSuggestion] = useState('')
  const [askingOnline, setAskingOnline] = useState(false)
  const [rating, setRating] = useState('5')
  const [feedback, setFeedback] = useState('')
  const products = (menu?.products ?? []).map((product) => {
    const translation = product.translations?.find((item) => item.locale === locale || (locale === 'ur-Latn' && item.locale === 'ur-rom'))
    return translation ? { ...product, name: translation.name, description: translation.description || product.description } : product
  })
  const currency = menu?.restaurant.currency ?? 'PKR'
  const categories = [...new Set(products.map((product) => product.category?.name ?? 'Other'))]
  const filtered = products.filter((product) =>
    (!category || (product.category?.name ?? 'Other') === category) &&
    `${product.name} ${product.description ?? ''}`.toLowerCase().includes(search.trim().toLowerCase()),
  )
  const cart = Object.entries(draft)
  const subtotal = cart.reduce((total, [id, item]) => {
    const product = products.find((candidate) => candidate.id === Number(id))
    if (!product) return total
    try { return total + item.qty * itemPrice(product, item) }
    catch { return total + item.qty * product.price_minor }
  }, 0)
  const canEdit = !!menu && !pending
  const unreachablePending = pending && (!device || pending.device !== device.id)
  const uncertain = pending?.blocked === 'uncertain' || (unreachablePending && pending.attempts > 0)

  function changeQuantity(id: number, delta: number) {
    workspace.changeDraft((current) => {
      const next = { ...current }
      const item = current[id]
      const qty = Math.max(0, Math.min(50, (item?.qty ?? 0) + delta))
      if (qty) next[id] = { ...item, qty }
      else delete next[id]
      return next
    })
  }

  return (
    <div className="guest-app">
      <header className="guest-header">
        <div className="guest-brand">
          <Utensils size={22} aria-hidden="true" />
          <strong>{menu?.restaurant.name ?? 'Table ordering'}</strong>
        </div>
        <select aria-label="Menu language" value={locale} onChange={(event) => setLocale(event.target.value)}>
          <option value="en">English</option><option value="ur">اردو</option><option value="ur-Latn">Roman Urdu</option>
        </select>
        <button className="connection" onClick={workspace.reconnect} aria-label="Reconnect to restaurant">
          {reachable === false ? <WifiOff size={15} aria-hidden="true" /> : <Wifi size={15} aria-hidden="true" />}
          {reachable === null ? 'Connecting' : reachable ? 'Connected' : 'Connection lost'}
        </button>
      </header>
      <main className="guest-main">
        {workspace.message && <div className="notice" role="status">{workspace.message}</div>}
        {reachable === false && (
          <div className="offline-banner" role="status">
            <WifiOff size={18} aria-hidden="true" />
            You can browse a saved menu and edit your cart. Orders need the restaurant Wi-Fi to arrive.
          </div>
        )}
        <div className="guest-intro">
          <div>
            {menu && <span className="table-label">{workspace.assignedTable?.name ?? menu.table.name}</span>}
            <h1>Explore the menu</h1>
          </div>
          {device && <button disabled={busy || !!pending} onClick={() => void workspace.leave()}>Leave table</button>}
        </div>
        <div className="guest-grid">
          <section aria-label="Menu">
            {menu ? (
              <>
                <label className="menu-search">
                  Search the menu
                  <input placeholder="Search dishes" value={search} onChange={(event) => setSearch(event.target.value)} />
                </label>
                <div className="category-list" aria-label="Menu categories">
                  <button aria-pressed={!category} onClick={() => setCategory('')}>All dishes</button>
                  {categories.map((name) => <button key={name} aria-pressed={category === name} onClick={() => setCategory(name)}>{name}</button>)}
                </div>
                <div className="menu-cards">
                  {filtered.map((product) => (
                    <article key={product.id} className="menu-card">
                      {product.image_url && <img src={product.image_url} alt="" loading="lazy" />}
                      <div className="menu-card-body">
                        <small>{product.category?.name} · Serves {product.serves}</small>
                        <h2 dir={locale === 'ur' ? 'rtl' : 'ltr'}>{product.name}</h2>
                        {product.description && <p dir={locale === 'ur' ? 'rtl' : 'ltr'}>{product.description}</p>}
                        {!!product.allergens?.length && <p>Allergens listed: {product.allergens.join(', ')}</p>}
                        <div className="menu-card-footer">
                          <strong>{money(product.price_minor, currency)}</strong>
                          <button disabled={!canEdit} aria-label={`Add ${product.name}`} onClick={() => changeQuantity(product.id, 1)}>
                            <Plus size={16} aria-hidden="true" /> Add
                          </button>
                        </div>
                      </div>
                    </article>
                  ))}
                </div>
                {!filtered.length && <p>No dishes match your search.</p>}
              </>
            ) : <p>{workspace.menuRevoked ? 'This menu link is unavailable. Ask a member of staff for help.' :
              reachable === false ? 'Connect to the restaurant Wi-Fi to load this menu for the first time.' : 'Loading the menu…'}</p>}
          </section>
          <aside className="guest-side" aria-label="Ordering">
            <section className="guest-panel" aria-label="Shopping cart">
              <h2><ShoppingBag size={20} aria-hidden="true" /> Your order</h2>
              {cart.length === 0 && <p className="muted">Add a dish to get started.</p>}
              {cart.map(([id, item]) => {
                const product = products.find((candidate) => candidate.id === Number(id))
                const name = product?.name ?? 'Unavailable dish'
                return (
                  <div key={id} className="cart-item">
                    <div className="cart-item-title">
                      <strong>{name}</strong>
                      <div className="quantity">
                        <button disabled={!!pending} aria-label={`Remove one ${name}`} onClick={() => changeQuantity(Number(id), -1)}><Minus size={14} /></button>
                        <span>{item.qty}</span>
                        <button disabled={!canEdit || !product} aria-label={`Add one ${name}`} onClick={() => changeQuantity(Number(id), 1)}><Plus size={14} /></button>
                      </div>
                    </div>
                    {product && <ItemOptions product={product} choice={item} currency={currency} disabled={!canEdit}
                      onChange={(change) => workspace.changeDraft((current) => current[Number(id)] ? {
                        ...current, [id]: { ...current[Number(id)], ...change(current[Number(id)]) },
                      } : current)} />}
                    <label className="note-label">
                      Kitchen note for {name}
                      <input maxLength={500} disabled={!!pending} placeholder="Optional instructions" value={item.note ?? ''}
                        onChange={(event) => {
                          const note = event.target.value
                          workspace.changeDraft((current) => current[Number(id)] ? {
                            ...current, [id]: { ...current[Number(id)], note },
                          } : current)
                        }} />
                    </label>
                  </div>
                )
              })}
              <div className="subtotal"><span>Estimated subtotal</span><strong>{money(subtotal, currency)}</strong></div>
              <p className="muted fine-print">Tax, service charges and offers are calculated by the restaurant.</p>
              {pending ? (
                <div className="pending-order" role="status">
                  <strong><Clock3 size={16} aria-hidden="true" />{pending.blocked === 'rejected' ? 'Review your order' : 'Awaiting restaurant confirmation'}</strong>
                  <p>{pending.reason ?? (unreachablePending
                    ? 'This order was prepared in a different table session.'
                    : 'The order is saved on this device. Keep this menu open to retry automatically.')}</p>
                  {uncertain && <p>Ask staff to check whether it arrived before placing another order.</p>}
                  {pending.blocked || unreachablePending
                    ? <button disabled={busy} onClick={() => {
                      if (!uncertain || window.confirm('Clear this pending order after checking with staff?')) void workspace.release()
                    }}>{pending.blocked === 'rejected' ? 'Return to cart' : 'Clear pending order'}</button>
                    : <button onClick={workspace.reconnect}>Retry now</button>}
                </div>
              ) : device && (
                <button className="primary wide" disabled={!cart.length || !menu || busy} onClick={() => void workspace.order()}>
                  {reachable === false ? 'Queue order' : 'Place order'} <ArrowRight size={16} aria-hidden="true" />
                </button>
              )}
              {!device && !pending && (
                <form className="join-form" onSubmit={(event) => {
                  event.preventDefault()
                  void workspace.join(pin)
                }}>
                  <label>Table PIN<input required value={pin} onChange={(event) => setPin(event.target.value)} inputMode="numeric" autoComplete="one-time-code" pattern="[0-9]{4}" maxLength={4} placeholder="4-digit PIN" /></label>
                  <button className="primary wide" disabled={busy || !menu}>Join table <ArrowRight size={16} aria-hidden="true" /></button>
                </form>
              )}
            </section>
            {menu && (
              <section className="guest-panel meal-panel">
                <h2><ChefHat size={20} aria-hidden="true" /> Plan a meal</h2>
                <div className="meal-fields">
                  <label>Guests<input type="number" min="1" max="50" value={diners} onChange={(event) => setDiners(event.target.valueAsNumber || 0)} /></label>
                  <label>Budget ({currency})<input type="number" min="1" value={budget} onChange={(event) => setBudget(event.target.valueAsNumber || 0)} /></label>
                </div>
                <button disabled={!canEdit || askingOnline} onClick={() => {
                  const meal = recommendMeal(products, diners, Math.round(budget * 100))
                  if (!meal) {
                    setSuggestion('No meal meets this guest count and estimated budget.')
                    return
                  }
                  void workspace.changeDraft(() => meal.draft).then((saved) => {
                    if (saved) setSuggestion(`Suggested meal added to cart · ${money(meal.cost, currency)} before charges`)
                  })
                }}>Use suggested meal</button>
                {menu.restaurant.online_advisor && device && <button disabled={!canEdit || reachable !== true || askingOnline} onClick={() => {
                  setAskingOnline(true)
                  setSuggestion('')
                  const budgetMinor = Math.round(budget * 100)
                  void workspace.onlineMeal(diners, budgetMinor).catch(() => recommendMeal(products, diners, budgetMinor)).then(async (meal) => {
                    if (!meal) {
                      setSuggestion('No meal meets this guest count and estimated budget.')
                      return
                    }
                    if (await workspace.changeDraft(() => meal.draft)) {
                      setSuggestion(`Suggested meal added to cart · ${money(meal.cost, currency)} before charges`)
                    }
                  }).finally(() => setAskingOnline(false))
                }}>Ask online meal advisor</button>}
                {suggestion && <p role="status">{suggestion}</p>}
              </section>
            )}
          </aside>
        </div>
        {!!workspace.orders.length && (
          <section aria-label="Confirmed orders" className="guest-orders">
            <h2>Order tracking</h2>
            <div className="products">{workspace.orders.map((order) => (
              <article key={order.id}>
                <small>{order.number}</small>
                <h3>{order.status}</h3>
                {order.items?.map((item) => <div className="line" key={item.id}>{item.qty} × {item.name_snapshot} <small>{item.status}</small></div>)}
                <p>{money(order.total_minor, currency)}</p>
              </article>
            ))}</div>
          </section>
        )}
        {device && (
          <section className="guest-panel service-panel">
            <h2><Bell size={20} aria-hidden="true" /> Need something?</h2>
            <div className="category-list">{Object.entries(requestTypes).map(([type, label]) => (
              <button key={type} disabled={busy || reachable === false} onClick={() => void workspace.request(type)}>{label}</button>
            ))}</div>
          </section>
        )}
        {device && workspace.orders.length > 0 && (
          <section className="guest-panel" aria-label="Restaurant feedback">
            <h2>How was your visit?</h2>
            <form onSubmit={(event) => {
              event.preventDefault()
              void workspace.feedback(Number(rating), feedback)
            }}>
              <label>Overall rating (out of 5)
                <select value={rating} onChange={(event) => setRating(event.target.value)}>
                  {[5, 4, 3, 2, 1].map((number) => <option key={number}>{number}</option>)}
                </select>
              </label>
              <label>Comments<input value={feedback} maxLength={1000} onChange={(event) => setFeedback(event.target.value)} /></label>
              <button className="primary" disabled={busy || reachable === false}>Send feedback</button>
            </form>
          </section>
        )}
      </main>
    </div>
  )
}
