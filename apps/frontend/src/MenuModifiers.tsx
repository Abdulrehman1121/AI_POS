import { useCallback, useEffect, useState, type FormEvent } from 'react'
import { api, errorMessage } from './api'

type Modifier = { id: number; name: string; price_delta_minor: number; is_active: boolean }
export type ModifierGroup = { id: number; name: string; min_select: number; max_select: number; products_count: number; options: Modifier[] }

type Save = (action: () => Promise<void>, message: string) => Promise<void>

export default function MenuModifiers({ product, groups, token, busy, save, reload }: {
  product: number; groups: ModifierGroup[]; token: string; busy: boolean; save: Save; reload: () => Promise<void>
}) {
  const [selected, select] = useState<number>()
  const [library, setLibrary] = useState<{ id: number; name: string }[]>([])
  const [problem, setProblem] = useState('')
  const loadGroups = useCallback(async (signal: AbortSignal = AbortSignal.timeout(8000)) => {
    setLibrary(await api<{ id: number; name: string }[]>('/staff/modifier-groups', token, undefined, signal))
  }, [token])
  useEffect(() => {
    const request = new AbortController()
    void loadGroups(request.signal).catch((error: unknown) => {
      if (!request.signal.aborted) setProblem(errorMessage(error))
    })
    return () => request.abort()
  }, [loadGroups])
  const group = groups.find(({ id }) => id === selected)
  const available = library.filter((entry) => !groups.some(({ id }) => id === entry.id))

  function updateLink(id: number, linked: boolean) {
    void save(async () => {
      await api(`/staff/menu-editor/${product}/modifier-links/${id}`, token, { linked }, AbortSignal.timeout(8000))
      await reload()
      select(linked ? id : undefined)
    }, linked ? 'Modifier group linked.' : 'Modifier group removed from dish.')
  }

  return <details><summary>Manage modifier groups</summary>
    {problem && <p role="alert">{problem}</p>}
    {available.length > 0 && <form onSubmit={(event) => {
      event.preventDefault()
      updateLink(Number(new FormData(event.currentTarget).get('group')), true)
    }}>
      <label>Existing modifier group<select aria-label="Existing modifier group" name="group" required defaultValue="">
        <option value="">Select a group to reuse</option>
        {available.map((entry) => <option key={entry.id} value={entry.id}>{entry.name}</option>)}
      </select></label>
      <button disabled={busy}>Link modifier group</button>
    </form>}
    <label>Modifier group to edit<select aria-label="Modifier group to edit" value={selected ?? ''} disabled={busy}
      onChange={(event) => select(Number(event.target.value) || undefined)}>
      <option value="">New modifier group</option>
      {groups.map((entry) => <option key={entry.id} value={entry.id}>{entry.name}</option>)}
    </select></label>
    <GroupForm key={`${selected ?? 'new'}-${group?.options.length ?? 0}`} group={group} busy={busy} submit={(payload) => save(async () => {
      const result = await api<{ id: number }>(`/staff/menu-editor/${product}/modifier-groups${group ? `/${group.id}` : ''}`, token, payload,
        AbortSignal.timeout(8000))
      await Promise.all([reload(), loadGroups()])
      select(result.id)
    }, 'Modifier group saved.')} />
    {group && <>
      <p>This group is used by {group.products_count} {group.products_count === 1 ? 'dish' : 'dishes'}.</p>
      <ul>{group.options.map((option) => <li key={option.id}>
        {option.name} · {option.is_active ? 'Available' : 'Retired'}{' '}
        <button disabled={busy} onClick={() => void save(async () => {
          await api(`/staff/modifier-groups/${group.id}/options/${option.id}/availability`, token, {
            is_active: !option.is_active,
          }, AbortSignal.timeout(8000))
          await reload()
        }, option.is_active ? 'Modifier option retired.' : 'Modifier option restored.')}>
          {option.is_active ? 'Retire' : 'Restore'} {option.name}
        </button>
      </li>)}</ul>
      <button type="button" disabled={busy} onClick={() => updateLink(group.id, false)}>Remove modifier group from this dish</button>
    </>}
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
      name: form.get('name'), update_shared: form.get('shared') === 'on', min_select: Number(form.get('minimum')), max_select: Number(form.get('maximum')), options,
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
    {group && group.products_count > 1 && <label>Apply these edits to all dishes using this group
      <input type="checkbox" name="shared" required />
    </label>}
    <div className="staff-actions">
      <button type="button" onClick={() => setAdditional((count) => count + 1)} disabled={busy || options.length >= 50}>Add option field</button>
      {additional > (group ? 0 : 1) && <button type="button" onClick={() => setAdditional((count) => count - 1)} disabled={busy}>Remove last new option</button>}
      <button disabled={busy}>Save modifier group</button>
    </div>
  </form>
}
