import { useEffect, useState } from 'react'
import { api, errorMessage, money } from './api'

type Translation = { locale: string; name: string; description: string | null }
type MenuItem = {
  id: number; name: string; price_minor: number; branch_price_minor: number | null; station_id: number | null
  branch_available: boolean | number; translations: Translation[]
}

export default function MenuEditor({ token, currency, onSaved }: {
  token: string; currency: string; onSaved: () => Promise<void>
}) {
  const [items, setItems] = useState<MenuItem[]>()
  const [selection, setSelection] = useState<number>()
  const [busy, setBusy] = useState(false)
  const [notice, setNotice] = useState('')
  const [stations, setStations] = useState<{ id: number; name: string }[]>([])

  useEffect(() => {
    const controller = new AbortController()
    void api<MenuItem[]>('/staff/menu-editor', token, undefined, controller.signal)
      .then(setItems).catch((error: unknown) => {
        if (!controller.signal.aborted) setNotice(errorMessage(error))
      })
    void api<{ id: number; name: string }[]>('/staff/kitchen/stations', token, undefined, controller.signal)
      .then(setStations).catch((error: unknown) => { if (!controller.signal.aborted) setNotice(errorMessage(error)) })
    return () => controller.abort()
  }, [token])

  const item = items?.find((product) => product.id === selection)
  return <section className="panel">
    <details><summary>Add a dish to the restaurant catalog</summary>
      <form onSubmit={(event) => {
        event.preventDefault()
        const form = event.currentTarget
        const fields = new FormData(form)
        const [whole, fraction = ''] = String(fields.get('price')).split('.')
        setBusy(true)
        setNotice('')
        void api<{ id: number }>('/staff/menu-editor', token, {
          name: fields.get('name'), description: fields.get('description'),
          price_minor: Number(whole) * 100 + Number(fraction.padEnd(2, '0')), serves: Number(fields.get('serves')),
        }, AbortSignal.timeout(8000)).then(async (created) => {
          setItems(await api<MenuItem[]>('/staff/menu-editor', token))
          setSelection(created.id)
          await onSaved()
          form.reset()
          setNotice('Dish added to the catalog.')
        }).catch((error: unknown) => setNotice(errorMessage(error))).finally(() => setBusy(false))
      }}>
        <label>New dish name<input name="name" required maxLength={120} /></label>
        <label>Description<textarea name="description" maxLength={1000} /></label>
        <label>Base price ({currency})<input name="price" required inputMode="decimal" pattern="[0-9]{1,6}(\.[0-9]{1,2})?" /></label>
        <label>Servings<input name="serves" type="number" min={1} max={100} required defaultValue={1} /></label>
        <button disabled={busy} className="primary">Add dish to catalog</button>
      </form>
    </details>
    <details><summary>Add a kitchen station to this branch</summary>
      <form onSubmit={(event) => {
        event.preventDefault()
        const form = event.currentTarget
        const fields = new FormData(form)
        setBusy(true)
        setNotice('')
        void api<{ id: number; name: string }>('/staff/kitchen/stations', token, Object.fromEntries(fields), AbortSignal.timeout(8000))
          .then((station) => {
            setStations((current) => [...current.filter((entry) => entry.id !== station.id), station])
            form.reset()
            setNotice('Kitchen station added.')
          }).catch((error: unknown) => setNotice(errorMessage(error))).finally(() => setBusy(false))
      }}>
        <label>Station name<input name="name" required maxLength={120} /></label>
        <label>Station code<input name="code" required maxLength={32} /></label>
        <button disabled={busy}>Add station</button>
      </form>
    </details>
    <label>Dish<select aria-label="Dish" disabled={busy} value={selection ?? ''} onChange={(event) => {
      setSelection(Number(event.target.value))
      setNotice('')
    }}>
      <option value="">Select a dish</option>
      {items?.map((product) => <option key={product.id} value={product.id}>{product.name}</option>)}
    </select></label>
    {notice && <p role="status">{notice}</p>}
    {item && <form key={item.id} onSubmit={(event) => {
      event.preventDefault()
      const form = new FormData(event.currentTarget)
      const price = String(form.get('price')).trim()
      const [whole, fraction = ''] = price.split('.')
      const translations = Object.fromEntries(['ur', 'ur-Latn'].flatMap((locale) => {
        const name = String(form.get(`${locale}-name`)).trim()
        const description = String(form.get(`${locale}-description`)).trim()
        return name ? [[locale, { name, description: description || null }]] : []
      }))
      const payload = {
        branch_price_minor: price ? Number(whole) * 100 + Number(fraction.padEnd(2, '0')) : null,
        branch_available: form.get('available') === 'on',
        station_id: Number(form.get('station')) || null,
        translations,
      }
      setBusy(true)
      void api(`/staff/menu-editor/${item.id}`, token, payload)
        .then(async () => {
          setItems(await api<MenuItem[]>('/staff/menu-editor', token))
          await onSaved()
          setNotice('Menu changes saved.')
        }).catch((error: unknown) => setNotice(errorMessage(error))).finally(() => setBusy(false))
    }}>
      <p>Base menu price {money(item.price_minor, currency)}</p>
      <label>Branch price ({currency})<input name="price" inputMode="decimal" pattern="[0-9]{1,6}(\.[0-9]{1,2})?"
        placeholder="Use base price" defaultValue={item.branch_price_minor === null ? '' : (item.branch_price_minor / 100).toFixed(2)} /></label>
      <label>Kitchen station<select aria-label="Dish kitchen station" name="station" defaultValue={item.station_id ?? ''}>
        <option value="">Use the menu or branch default</option>
        {stations.map((station) => <option key={station.id} value={station.id}>{station.name}</option>)}
      </select></label>
      <label>Available at this branch <input name="available" type="checkbox" defaultChecked={!!item.branch_available} /></label>
      {([['ur', 'Urdu'], ['ur-Latn', 'Roman Urdu']] as const).map(([locale, label]) => {
        const translation = item.translations.find((entry) => entry.locale === locale)
        return <fieldset key={locale}>
          <legend>{label}</legend>
          <label>Dish name<input dir={locale === 'ur' ? 'rtl' : 'ltr'} name={`${locale}-name`} maxLength={120} defaultValue={translation?.name} /></label>
          <label>Description<textarea dir={locale === 'ur' ? 'rtl' : 'ltr'} name={`${locale}-description`} maxLength={1000} defaultValue={translation?.description ?? ''} /></label>
        </fieldset>
      })}
      <button className="primary" disabled={busy}>Save menu changes</button>
    </form>}
  </section>
}
