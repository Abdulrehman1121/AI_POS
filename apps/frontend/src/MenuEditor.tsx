import { useEffect, useState } from 'react'
import { api, errorMessage, money } from './api'
import MenuModifiers, { type ModifierGroup } from './MenuModifiers'

type Category = {
  id: number; name: string; service_role: string; is_active: boolean
  available_from: string | null; available_until: string | null
}
type Variation = { id: number; name: string; price_delta_minor: number; is_active: boolean | number; is_default: boolean | number }
const roles = [['main', 'Main course'], ['combo', 'Combo'], ['side', 'Side'], ['drink', 'Drink'], ['dessert', 'Dessert'], ['other', 'Other']]
const minor = (amount: FormDataEntryValue | null) => Math.round(Number(amount) * 100)

type Translation = { locale: string; name: string; description: string | null }
type MenuItem = {
  id: number; name: string; price_minor: number; branch_price_minor: number | null; station_id: number | null
  branch_available: boolean | number; translations: Translation[]; category_id: number | null; variations: Variation[]; modifier_groups: ModifierGroup[]
}

export default function MenuEditor({ token, currency, onSaved }: {
  token: string; currency: string; onSaved: () => Promise<void>
}) {
  const [items, setItems] = useState<MenuItem[]>()
  const [selection, setSelection] = useState<number>()
  const [categories, setCategories] = useState<Category[]>([])
  const [categorySelection, setCategorySelection] = useState<number>()
  const [variationSelection, setVariationSelection] = useState<number>()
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
    void api<Category[]>('/staff/menu-categories', token, undefined, controller.signal)
      .then(setCategories).catch((error: unknown) => { if (!controller.signal.aborted) setNotice(errorMessage(error)) })
    return () => controller.abort()
  }, [token])

  const item = items?.find((product) => product.id === selection)
  const category = categories.find(({ id }) => id === categorySelection)
  const variation = item?.variations.find(({ id }) => id === variationSelection)

  async function saveCatalog(action: () => Promise<void>, message: string) {
    setBusy(true)
    setNotice('')
    try {
      await action()
      await onSaved()
      setNotice(message)
    } catch (error) { setNotice(errorMessage(error)) }
    finally { setBusy(false) }
  }

  return <section className="panel">
    <details><summary>Manage menu categories</summary>
      <label>Category to edit<select aria-label="Category to edit" value={categorySelection ?? ''} onChange={(event) => setCategorySelection(Number(event.target.value) || undefined)}>
        <option value="">New category</option>
        {categories.map((entry) => <option key={entry.id} value={entry.id}>{entry.name}</option>)}
      </select></label>
      <form key={category?.id ?? 'new'} onSubmit={(event) => {
        event.preventDefault()
        const form = new FormData(event.currentTarget)
        void saveCatalog(async () => {
          const saved = await api<{ id: number }>(`/staff/menu-categories${category ? `/${category.id}` : ''}`, token, {
            name: form.get('name'), service_role: form.get('role'), is_active: form.get('active') === 'on',
            available_from: form.get('available_from') || null, available_until: form.get('available_until') || null,
          }, AbortSignal.timeout(8000))
          setCategories(await api<Category[]>('/staff/menu-categories', token))
          setCategorySelection(saved.id)
        }, 'Category saved.')
      }}>
        <label>Category name<input name="name" defaultValue={category?.name} maxLength={120} required /></label>
        <label>Service role<select name="role" defaultValue={category?.service_role ?? 'other'}>
          {roles.map(([value, label]) => <option key={value} value={value}>{label}</option>)}
        </select></label>
        <label>Show category on the menu<input name="active" type="checkbox" defaultChecked={category?.is_active ?? true} /></label>
        <fieldset>
          <legend>Daily menu hours in restaurant time</legend>
          <label>Available from<input type="time" name="available_from" defaultValue={category?.available_from?.slice(0, 5)} /></label>
          <label>Available until<input type="time" name="available_until" defaultValue={category?.available_until?.slice(0, 5)} /></label>
        </fieldset>
        <button disabled={busy}>Save category</button>
      </form>
    </details>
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
          category_id: Number(fields.get('category')) || null,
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
        <label>New dish category<select aria-label="New dish category" name="category">
          <option value="">Main menu</option>
          {categories.map((entry) => <option key={entry.id} value={entry.id}>{entry.name}</option>)}
        </select></label>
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
      setVariationSelection(undefined)
      setNotice('')
    }}>
      <option value="">Select a dish</option>
      {items?.map((product) => <option key={product.id} value={product.id}>{product.name}</option>)}
    </select></label>
    {notice && <p role="status">{notice}</p>}
    {item && <form key={`dish-${item.id}`} onSubmit={(event) => {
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
        category_id: Number(form.get('category')) || null,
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
      <label>Dish category<select aria-label="Dish category" name="category" defaultValue={item.category_id ?? ''}>
        <option value="">Uncategorized</option>
        {categories.map((entry) => <option key={entry.id} value={entry.id}>{entry.name}</option>)}
      </select></label>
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
    {item && <details key={`variations-${item.id}`}><summary>Manage dish variations</summary>
      <label>Variation to edit<select aria-label="Variation to edit" value={variationSelection ?? ''} onChange={(event) => setVariationSelection(Number(event.target.value) || undefined)}>
        <option value="">New variation</option>
        {item.variations.map((entry) => <option key={entry.id} value={entry.id}>{entry.name}</option>)}
      </select></label>
      <form key={variation?.id ?? 'new'} onSubmit={(event) => {
        event.preventDefault()
        const form = new FormData(event.currentTarget)
        void saveCatalog(async () => {
          const saved = await api<{ id: number }>(`/staff/menu-editor/${item.id}/variations${variation ? `/${variation.id}` : ''}`, token, {
            name: form.get('name'), price_delta_minor: minor(form.get('price')),
            is_active: form.get('active') === 'on', is_default: form.get('default') === 'on',
          }, AbortSignal.timeout(8000))
          setItems(await api<MenuItem[]>('/staff/menu-editor', token))
          setVariationSelection(saved.id)
        }, 'Variation saved.')
      }}>
        <label>Variation name<input name="name" defaultValue={variation?.name} maxLength={100} required /></label>
        <label>Price adjustment ({currency})<input name="price" type="number" min="-999999.99" max="999999.99" step="0.01"
          defaultValue={((variation?.price_delta_minor ?? 0) / 100).toFixed(2)} required /></label>
        <label>Available to order<input name="active" type="checkbox" defaultChecked={!variation || !!variation.is_active} /></label>
        <label>Default variation<input name="default" type="checkbox" defaultChecked={!!variation?.is_default} /></label>
        <button disabled={busy}>Save variation</button>
      </form>
    </details>}
    {item && <MenuModifiers key={`modifiers-${item.id}`} product={item.id} groups={item.modifier_groups} token={token} busy={busy}
      save={saveCatalog} reload={async () => setItems(await api<MenuItem[]>('/staff/menu-editor', token))} />}
  </section>
}
