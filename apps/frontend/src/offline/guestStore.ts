import Dexie, { type Table } from 'dexie'

export type Product = {
  id: number
  name: string
  price_minor: number
  serves: number
  description: string | null
  category: { name: string; service_role: string } | null
  allergens: string[] | null
  image_url?: string | null
}

export type Menu = {
  table: { name: string; public_id: string }
  restaurant: { name: string; currency: string }
  products: Product[]
}

export type Order = {
  id: number
  number: string
  status: string
  total_minor: number
  items: { id: number; name_snapshot: string; qty: number; status: string }[]
}

export type OrderLine = {
  product_id: number
  qty: number
  note?: string
  expected_unit_price_minor: number
}

export type Draft = Record<number, { qty: number; note?: string }>

export type PendingOrder = {
  idempotencyKey: string
  device: string
  lines: OrderLine[]
  attempts: number
  nextAttempt: number
  reason?: string
  blocked?: 'rejected' | 'uncertain'
}

export type GuestRecord = {
  qr: string
  menu?: Menu
  draft?: Draft
  pending?: PendingOrder
}

class GuestDatabase extends Dexie {
  declare records: Table<GuestRecord, string>

  constructor() {
    super('trifold-guest')
    this.version(1).stores({ records: 'qr' })
  }
}

export const guestDatabase = new GuestDatabase()

export async function updateGuest(qr: string, update: (record: GuestRecord) => GuestRecord) {
  return guestDatabase.transaction('rw', guestDatabase.records, async () => {
    const record = await guestDatabase.records.get(qr) ?? { qr }
    await guestDatabase.records.put(update(record))
  })
}

export type GuestDevice = { token: string; id: string }

export function readDevice(qr: string): GuestDevice | null {
  try {
    const raw = sessionStorage.getItem(`trifold-table:${qr}`)
    return raw ? JSON.parse(raw) as GuestDevice : null
  } catch {
    return null
  }
}

export function saveDevice(qr: string, device: GuestDevice | null) {
  const key = `trifold-table:${qr}`
  if (device) sessionStorage.setItem(key, JSON.stringify(device))
  else sessionStorage.removeItem(key)
}
