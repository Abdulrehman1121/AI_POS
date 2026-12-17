import { useCallback, useEffect, useState } from 'react'
import { api, errorMessage } from './api'

type Floor = { id: number; name: string }
type Table = {
  id: number; floor_id: number; name: string; number: string; capacity: number;
  occupancy: string; pos_x: number; pos_y: number; shape: 'rect' | 'round'
}
type Plan = { floors: Floor[]; tables: Table[] }

export default function FloorPlan({ token, onSaved }: { token: string; onSaved: () => Promise<void> }) {
  const [plan, setPlan] = useState<Plan>()
  const [selectedFloor, setSelectedFloor] = useState<number>()
  const [selectedTable, setSelectedTable] = useState<number>()
  const [message, setMessage] = useState('')
  const [busy, setBusy] = useState(false)
  const refresh = useCallback(async () => {
    setPlan(await api<Plan>('/staff/floor-plan', token, undefined, AbortSignal.timeout(8000)))
  }, [token])
  useEffect(() => {
    void Promise.resolve().then(refresh).catch((error: unknown) => setMessage(errorMessage(error)))
  }, [refresh])

  async function run(task: () => Promise<void>, messageText: string) {
    setBusy(true)
    setMessage('')
    try {
      await task()
      await refresh()
      await onSaved()
      setMessage(messageText)
    } catch (error) { setMessage(errorMessage(error)) }
    finally { setBusy(false) }
  }

  const floor = selectedFloor ?? plan?.floors[0]?.id
  const tables = plan?.tables.filter((table) => table.floor_id === floor) ?? []
  const table = tables.find((entry) => entry.id === selectedTable)

  return <section>
    {message && <p className="notice" role="status">{message}</p>}
    <form className="panel" onSubmit={(event) => {
      event.preventDefault()
      const form = event.currentTarget
      const name = new FormData(form).get('name')
      void run(async () => {
        const created = await api<Floor>('/staff/floor-plan/floors', token, { name }, AbortSignal.timeout(8000))
        setSelectedFloor(created.id)
        setSelectedTable(undefined)
        form.reset()
      }, 'Floor saved.')
    }}>
      <label>New floor name<input name="name" required maxLength={120} /></label>
      <button className="primary" disabled={busy}>Add floor</button>
    </form>
    <label>Floor<select aria-label="Selected floor" value={floor ?? ''} onChange={(event) => {
      setSelectedFloor(Number(event.target.value))
      setSelectedTable(undefined)
    }}>
      {plan?.floors.map((entry) => <option key={entry.id} value={entry.id}>{entry.name}</option>)}
    </select></label>
    {floor !== undefined && <>
      <label>Table to edit<select aria-label="Table to edit" value={selectedTable ?? ''} onChange={(event) =>
        setSelectedTable(event.target.value ? Number(event.target.value) : undefined)}>
        <option value="">New table</option>
        {tables.map((entry) => <option key={entry.id} value={entry.id}>{entry.name}</option>)}
      </select></label>
      <div className="floor-scroll" aria-label="Floor layout">
        <div className="floor-map" style={{
          width: Math.max(450, ...tables.map((entry) => entry.pos_x + 125)),
          height: Math.max(260, ...tables.map((entry) => entry.pos_y + 110)),
        }}>
          {tables.map((entry) => <button key={entry.id} type="button" className={`floor-table ${entry.shape}`}
            style={{ left: entry.pos_x, top: entry.pos_y }} aria-pressed={selectedTable === entry.id}
            onClick={() => setSelectedTable(entry.id)}>{entry.name}<small>{entry.occupancy}</small></button>)}
        </div>
      </div>
      <form className="panel" key={table?.id ?? floor} onSubmit={(event) => {
        event.preventDefault()
        const form = event.currentTarget
        const values = new FormData(form)
        void run(async () => {
          const saved = await api<Table>(`/staff/floor-plan/tables${table ? `/${table.id}` : ''}`, token, {
            floor_id: floor, name: values.get('name'), number: values.get('number'), shape: values.get('shape'),
            capacity: Number(values.get('capacity')), pos_x: Number(values.get('pos_x')), pos_y: Number(values.get('pos_y')),
          }, AbortSignal.timeout(8000))
          setSelectedTable(saved.id)
        }, 'Table saved.')
      }}>
        <h2>{table ? `Edit ${table.name}` : 'New table'}</h2>
        <label>Table name<input name="name" maxLength={120} required defaultValue={table?.name} /></label>
        <label>Table number<input name="number" maxLength={16} required defaultValue={table?.number} /></label>
        <label>Capacity<input name="capacity" type="number" min={1} max={100} required defaultValue={table?.capacity ?? 4} /></label>
        <label>Shape<select name="shape" defaultValue={table?.shape ?? 'rect'}><option value="rect">Rectangle</option><option value="round">Round</option></select></label>
        <label>Horizontal position<input name="pos_x" type="number" min={0} max={4000} required defaultValue={table?.pos_x ?? 40} /></label>
        <label>Vertical position<input name="pos_y" type="number" min={0} max={4000} required defaultValue={table?.pos_y ?? 40} /></label>
        <button className="primary" disabled={busy}>Save table</button>
      </form>
    </>}
  </section>
}
