import type { ItemChoice, Product } from './guestStore'

export function itemPrice(product: Product, choice: ItemChoice) {
  const variant = product.variations?.find((option) => option.id === (choice.variation_id ?? product.default_variation_id))
  if (choice.variation_id !== undefined && !variant) throw new Error(`Choose an available variation for ${product.name}.`)
  const groups = product.modifier_groups ?? []
  const selected = new Set(choice.modifier_ids ?? [])
  const options = groups.flatMap((group) => group.options)
  if ([...selected].some((id) => !options.some((option) => option.id === id))) {
    throw new Error(`Review the available extras for ${product.name}.`)
  }
  for (const group of groups) {
    const count = group.options.filter((option) => selected.has(option.id)).length
    if (count < group.minimum || count > Math.max(group.minimum, group.maximum)) {
      throw new Error(`Review ${group.name} for ${product.name}.`)
    }
  }
  const base = product.base_price_minor ?? product.price_minor
  const variationPrice = Math.max(0, base + (variant?.price_delta_minor ?? 0))
  return Math.max(0, variationPrice + options.reduce((sum, option) =>
    sum + (selected.has(option.id) ? option.price_delta_minor : 0), 0))
}
