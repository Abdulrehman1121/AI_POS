import { describe, expect, it } from 'vitest'
import type { Product } from './guestStore'
import { recommendMeal } from './meal'

function dish(id: number, price: number, serves: number, role = 'main'): Product {
  return {
    id, name: `Dish ${id}`, price_minor: price, serves,
    category: { name: role, service_role: role }, description: null, allergens: null,
  }
}

describe('offline meal recommendation', () => {
  it('uses multiple menu items for five guests within budget and excludes drinks', () => {
    const suggestions = recommendMeal([
      dish(1, 700, 2), dish(2, 1000, 3), dish(3, 50, 1, 'drink'),
    ], 5, 1700)

    expect(suggestions).toEqual({ cost: 1700, draft: { 1: { qty: 1 }, 2: { qty: 1 } } })
  })

  it('reports no match when the budget cannot cover five portions', () => {
    expect(recommendMeal([dish(1, 400, 2)], 5, 799)).toBeNull()
  })
})
