import { itemPrice } from './itemPrice'
import { liveQuery } from 'dexie'
import { useCallback, useEffect, useRef, useState } from 'react'
import { api, ApiError, errorMessage } from '../api'
import {
  guestDatabase, readDevice, saveDevice, updateGuest,
  type Draft, type GuestRecord, type Menu, type Order, type PendingOrder,
} from './guestStore'

const timeout = () => AbortSignal.timeout(8_000)

export function useGuestWorkspace(qr: string) {
  const [record, setRecord] = useState<GuestRecord>()
  const [liveMenu, setLiveMenu] = useState<Menu>()
  const [device, setDevice] = useState(() => readDevice(qr))
  const [sessionTable, setSessionTable] = useState<{ token: string; table: Menu['table'] }>()
  const [orders, setOrders] = useState<Order[]>([])
  const [message, setMessage] = useState('')
  const [reachable, setReachable] = useState<boolean | null>(null)
  const [menuRevoked, setMenuRevoked] = useState(false)
  const [busy, setBusy] = useState(false)
  const sending = useRef(false)
  const checkingMenu = useRef(false)

  const menu = menuRevoked ? undefined : liveMenu ?? record?.menu
  const pending = record?.pending
  const draft = record?.draft ?? {}
  const token = device?.token
  const assignedTable = token && sessionTable?.token === token ? sessionTable.table : undefined
  const menuQr = assignedTable?.public_id ?? qr

  const refreshMenu = useCallback(async () => {
    if (checkingMenu.current) return
    checkingMenu.current = true
    try {
      const value = await api<Menu>(`/menu/${encodeURIComponent(menuQr)}`, '', undefined, timeout())
      setReachable(true)
      setMenuRevoked(false)
      setLiveMenu(value)
      await updateGuest(qr, (state) => ({
        ...state, menu: menuQr !== qr && state.menu ? { ...value, table: state.menu.table } : value,
      }))
    } catch (error) {
      if (error instanceof ApiError) {
        setReachable(error.status < 500)
        if ([403, 404, 410].includes(error.status)) {
          setMenuRevoked(true)
          setMessage(errorMessage(error))
          await updateGuest(qr, (state) => ({ ...state, menu: undefined })).catch(() => undefined)
        }
      } else {
        setReachable(false)
      }
    } finally {
      checkingMenu.current = false
    }
  }, [menuQr, qr])

  const refreshOrders = useCallback(async () => {
    if (!token) return
    try {
      const current = await api<{ orders: Order[]; table: Menu['table'] }>('/guest/orders?include=table', token, undefined, timeout())
      setOrders(current.orders)
      setSessionTable({ token, table: current.table })
      setReachable(true)
    } catch (error) {
      if (error instanceof ApiError && error.status === 401) {
        // Retain the record of an outstanding order even when its session expires.
        setOrders([])
        setDevice(null)
        try { saveDevice(qr, null) } catch { /* The browser may block browser storage. */ }
        setMessage(errorMessage(error))
      } else if (!(error instanceof ApiError) || error.status >= 500) {
        setReachable(false)
      }
    }
  }, [qr, token])

  const retry = useCallback(async (force = false) => {
    if (!device || sending.current) return
    sending.current = true
    let job: PendingOrder | undefined
    try {
      await updateGuest(qr, (state) => {
        const current = state.pending
        if (!current || current.device !== device.id || current.blocked ||
            (!force && current.nextAttempt > Date.now())) return state

        const attempts = current.attempts + 1
        const wait = Math.min(60_000, 1000 * 2 ** Math.min(attempts, 6))
        job = { ...current, attempts, nextAttempt: Date.now() + wait + 8_000 }
        return { ...state, pending: job }
      })
      if (!job) return
      const attempt = job
      try {
        const result = await api<{ order: Order }>('/guest/orders', device.token, {
          lines: attempt.lines,
          idempotency_key: attempt.idempotencyKey,
        }, timeout())
        setReachable(true)
        setOrders((current) => [result.order, ...current.filter((order) => order.id !== result.order.id)])
        setMessage(`Order received · ${result.order.number}`)
        await updateGuest(qr, (state) => state.pending?.idempotencyKey === attempt.idempotencyKey
          ? { ...state, pending: undefined, draft: {} } : state)
      } catch (error) {
        let next: PendingOrder = { ...attempt }
        if (error instanceof ApiError) {
          setReachable(error.status < 500)
          if (error.status === 422) {
            next = { ...next, blocked: 'rejected', reason: error.message }
            void refreshMenu()
          } else if ([401, 403, 404, 409, 410].includes(error.status)) {
            next = { ...next, blocked: 'uncertain', reason: error.message }
          } else {
            next.nextAttempt = Math.max(next.nextAttempt, Date.now() + error.retryAfterMs)
          }
        } else {
          setReachable(false)
        }
        await updateGuest(qr, (state) => state.pending?.idempotencyKey === attempt.idempotencyKey
          ? { ...state, pending: next } : state)
      }
    } catch (error) {
      setMessage(`Could not update this device’s order storage. ${errorMessage(error)}`)
    } finally {
      sending.current = false
    }
  }, [device, qr, refreshMenu])

  useEffect(() => {
    const subscription = liveQuery(() => guestDatabase.records.get(qr)).subscribe({
      next: (value) => setRecord(value ?? { qr }),
      error: () => setMessage('This browser could not open offline storage. Allow site storage to prepare and send orders.'),
    })
    return () => subscription.unsubscribe()
  }, [qr])

  useEffect(() => {
    void Promise.resolve().then(refreshMenu)
    const reconnect = () => {
      void refreshMenu()
      void refreshOrders()
      void retry(true)
    }
    const offline = () => setReachable(false)
    const menuTimer = window.setInterval(() => void refreshMenu(), 30_000)
    window.addEventListener('online', reconnect)
    window.addEventListener('offline', offline)
    return () => {
      window.clearInterval(menuTimer)
      window.removeEventListener('online', reconnect)
      window.removeEventListener('offline', offline)
    }
  }, [refreshMenu, refreshOrders, retry])

  useEffect(() => {
    if (!token) return
    void Promise.resolve().then(refreshOrders)
    const timer = window.setInterval(() => void refreshOrders(), 12_000)
    return () => window.clearInterval(timer)
  }, [refreshOrders, token])

  useEffect(() => {
    if (!pending || pending.blocked || pending.device !== device?.id) return
    const timer = window.setTimeout(() => void retry(), Math.max(0, pending.nextAttempt - Date.now()))
    return () => window.clearTimeout(timer)
  }, [device, pending, retry])

  async function run(action: () => Promise<void>) {
    setBusy(true)
    setMessage('')
    try { await action() }
    catch (error) { setMessage(errorMessage(error)) }
    finally { setBusy(false) }
  }

  const changeDraft = async (change: (value: Draft) => Draft) => {
    try {
      await updateGuest(qr, (state) => {
        if (state.pending) throw new Error('Resolve the pending order before editing your cart.')
        return { ...state, draft: change(state.draft ?? {}) }
      })
      return true
    } catch (error) {
      setMessage(errorMessage(error))
      return false
    }
  }

  const order = () => run(async () => {
    if (!device || !menu) return
    const idempotencyKey = crypto.randomUUID()
    const products = new Map(menu.products.map((product) => [product.id, product]))
    await updateGuest(qr, (state) => {
      if (state.pending) return state
      const lines = Object.entries(state.draft ?? {}).map(([id, item]) => {
        const idNumber = Number(id)
        const product = products.get(idNumber)
        if (product === undefined) throw new Error('Remove items that are no longer on the menu.')
        return { product_id: idNumber, ...item, expected_unit_price_minor: itemPrice(product, item) }
      })
      if (!lines.length || lines.length > 40) throw new Error('An order can contain 1 to 40 distinct dishes.')
      return {
        ...state,
        pending: { idempotencyKey, device: device.id, lines, attempts: 0, nextAttempt: 0 },
      }
    })
  })

  const join = (pin: string) => run(async () => {
    const result = await api<{ token: string }>(`/menu/${encodeURIComponent(qr)}/join`, '', { pin }, timeout())
    const next = { token: result.token, id: crypto.randomUUID() }
    saveDevice(qr, next)
    setDevice(next)
    setReachable(true)
  })

  const leave = () => run(async () => {
    if (pending) throw new Error('Resolve the pending order before leaving the table.')
    await updateGuest(qr, (state) => ({ ...state, draft: {} }))
    saveDevice(qr, null)
    setDevice(null)
    setOrders([])
  })

  const release = () => run(async () => {
    await updateGuest(qr, (state) => {
      if (state.pending?.idempotencyKey !== pending?.idempotencyKey) return state
      return { ...state, pending: undefined, draft: pending?.blocked === 'rejected' ? state.draft : {} }
    })
    void refreshMenu()
  })

  const request = (type: string) => run(async () => {
    if (!token) return
    await api('/guest/service', token, { type }, timeout())
    setMessage('Request received')
  })

  const onlineMeal = async (diners: number, budgetMinor: number) => {
    if (!token) throw new Error('Join the table to request online meal advice.')
    const result = await api<{ lines: { id: number; qty: number }[]; cost_minor: number }>('/guest/meal-advice', token, {
      diners, budget_minor: budgetMinor,
    }, timeout())
    return { cost: result.cost_minor, draft: Object.fromEntries(result.lines.map((line) => [line.id, { qty: line.qty }])) }
  }

  const feedback = (overall: number, comments: string) => run(async () => {
    if (!token) return
    await api('/guest/feedback', token, { overall, comments }, timeout())
    setMessage('Thank you. The restaurant received your feedback.')
  })

  return {
    menu, assignedTable, draft, pending, device, busy, orders, message, reachable, menuRevoked,
    join, leave, changeDraft, order, release, request, feedback, onlineMeal,
    reconnect: () => { void refreshMenu(); void refreshOrders(); void retry(true) },
  }
}
