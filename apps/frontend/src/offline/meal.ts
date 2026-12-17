import type { Draft, Product } from './guestStore'

export function recommendMeal(products: Product[], diners: number, budgetMinor: number) {
  if (!Number.isInteger(diners) || diners < 1 || diners > 50 || budgetMinor <= 0) return null

  const mealCategories = new Set(['main', 'combo'])
  const mains = products.filter((product) => mealCategories.has(product.category?.service_role ?? ''))
  const choices = (mains.length > 0 ? mains : products.filter((product) =>
    !['drink', 'dessert', 'side'].includes(product.category?.service_role ?? ''),
  )).filter((product) => product.serves > 0 && !product.modifier_groups?.some((group) => group.minimum > 0) && product.price_minor <= budgetMinor)
  const portions: Array<{ cost: number; draft: Draft } | undefined> = [{ cost: 0, draft: {} }]
  for (let served = 0; served < diners; served++) {
    const current = portions[served]
    if (!current) continue

    for (const product of choices) {
      const next = Math.min(diners, served + product.serves)
      const cost = current.cost + product.price_minor
      if (cost > budgetMinor || (portions[next]?.cost ?? Infinity) <= cost) continue

      const qty = (current.draft[product.id]?.qty ?? 0) + 1
      const draft = { ...current.draft, [product.id]: { qty } }
      if (Object.keys(draft).length <= 40) portions[next] = { cost, draft }
    }
  }
  return portions[diners] ?? null
}
