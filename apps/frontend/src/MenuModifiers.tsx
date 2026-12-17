import { useState, type FormEvent } from 'react'
import { api } from './api'

type Modifier = { id: number; name: string; price_delta_minor: number }
export type ModifierGroup = { id: number; name: string; min_select: number; max_select: number; options: Modifier[] }

type Save = (action: () => Promise<void>, message: string) => Promise<void>

export default function MenuModifiers({ product, groups, token, busy, save, reload }: {
  product: number; groups: ModifierGroup[]; token: string; busy: boolean; save: Save; reload: () => Promise<void>
}) {
  const [selected, select] = useState<number>()
  const group = groups.find(({ id }) => id === selected)
  return <details><summary>Manage modifier groups</summary>
    <label>Modifier group to edit<select aria-label="Modifier group to edit" value={selected ?? ''} disabled={busy}
      onChange={(event) => select(Number(event.target.value) || undefined)}>
      <option value="">New modifier group</option>
      {groups.map((entry) => <option key={entry.id} value={entry.id}>{entry.name}</option>)}
    </select></label>
    <GroupForm key={`${selected ?? 'new'}-${group?.options.length ?? 0}`} group={group} busy={busy} submit={(payload) => save(async () => {
      const result = await api<{ id: number }>(`/staff/menu-editor/${product}/modifier-groups${group ? `/${group.id}` : ''}`, token, payload,
        AbortSignal.timeout(8000))
      await reload()
      select(result.id)
    }, 'Modifier group saved.')} />
  </details>
}

function GroupForm({ group, busy, submit }: {
  group?: ModifierGroup; busy: boolean; submit: (data: unknown) => Promise<void>
}) {
  const [additional, setAdditional] = useState(group ? 0 : 1)
  function submitForm(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    const form = new FormData(event.currentTarget)
    const options = form.getAll('option-name').map((name, index) => ({
      id: group?.options[index]?.id ?? null,
      name,
      price_delta_minor: Math.round(Number(form.getAll('option-price')[index]) * 100),
    }))
    void submit({
      name: form.get('name'), min_select: Number(form.get('minimum')), max_select: Number(form.get('maximum')), options,
    })
  }
  const options = [...(group?.options ?? []), ...Array<undefined>(additional).fill(undefined)]
  return <form onSubmit={submitForm}>
    <label>Modifier group name<input name="name" defaultValue={group?.name} required maxLength={120} /></label>
    <label>Minimum selections<input name="minimum" type="number" min={0} max={30} defaultValue={group?.min_select ?? 0} required /></label>
    <label>Maximum selections<input name="maximum" type="number" min={1} max={30} defaultValue={group?.max_select ?? 1} required /></label>
    {options.map((option, index) => <fieldset key={option?.id ? `option-${option.id}` : `new-${index}`}>
      <legend>Option {index + 1}</legend>
      <label>Option name<input name="option-name" defaultValue={option?.name} required maxLength={120} /></label>
      <label>Option price adjustment<input name="option-price" type="number" min="-999999.99" max="999999.99" step="0.01"
        defaultValue={((option?.price_delta_minor ?? 0) / 100).toFixed(2)} required /></label>
    </fieldset>)}
    <div className="staff-actions">
      <button type="button" onClick={() => setAdditional((count) => count + 1)} disabled={busy || options.length >= 50}>Add option field</button>
      {additional > (group ? 0 : 1) && <button type="button" onClick={() => setAdditional((count) => count - 1)} disabled={busy}>Remove last new option</button>}
      <button disabled={busy}>Save modifier group</button>
    </div>
  </form>
}
