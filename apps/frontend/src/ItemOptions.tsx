import { money } from './api'
import type { ItemChoice, Product } from './offline/guestStore'

export default function ItemOptions({ product, choice, currency, disabled, onChange }: {
  product: Product; choice: ItemChoice; currency: string; disabled: boolean
  onChange: (change: (current: ItemChoice) => ItemChoice) => void
}) {
  const variation = choice.variation_id ?? product.default_variation_id ?? ''
  return <>
    {!!product.variations?.length && <label>Variation for {product.name}
      <select disabled={disabled} value={variation} onChange={(event) =>
        {
          const id = Number(event.target.value)
          onChange((current) => ({ ...current, variation_id: id }))
        }}>
        {!product.variations.some((option) => option.id === variation) && <option value="">Choose variation</option>}
        {product.variations.map((option) => <option key={option.id} value={option.id}>
          {option.name} · {money(Math.max(0, (product.base_price_minor ?? product.price_minor) + option.price_delta_minor), currency)}
        </option>)}
      </select>
    </label>}
    {product.modifier_groups?.map((group) => <fieldset key={group.id} disabled={disabled}>
      <legend>{group.name}{group.minimum > 0 && ` · Choose at least ${group.minimum}`}</legend>
      {group.options.map((option) => <label key={option.id}>
        <input type="checkbox" checked={choice.modifier_ids?.includes(option.id) ?? false}
          onChange={(event) => {
            const checked = event.target.checked
            onChange((current) => {
              const ids = new Set(current.modifier_ids)
              if (checked) ids.add(option.id)
              else ids.delete(option.id)
              return { ...current, modifier_ids: [...ids] }
            })
          }} /> {option.name}{option.price_delta_minor !== 0 && ` · ${money(option.price_delta_minor, currency)}`}
      </label>)}
    </fieldset>)}
  </>
}
