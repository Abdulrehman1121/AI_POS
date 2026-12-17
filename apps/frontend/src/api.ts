export class ApiError extends Error {
  readonly status: number
  readonly retryAfterMs: number

  constructor(status: number, message: string, retryAfterMs = 0) {
    super(message)
    this.name = 'ApiError'
    this.status = status
    this.retryAfterMs = retryAfterMs
  }
}

export async function api<T>(path: string, token = '', body?: unknown, signal?: AbortSignal): Promise<T> {
  const response = await request(path, token, body, signal)
  return response.status === 204 ? undefined as T : await response.json() as T
}

export async function downloadFile(path: string, token: string, filename: string, signal: AbortSignal) {
  const response = await request(path, token, undefined, signal)
  const url = URL.createObjectURL(await response.blob())
  const link = document.createElement('a')
  link.href = url
  link.download = filename
  link.click()
  window.setTimeout(() => URL.revokeObjectURL(url), 30_000)
}

async function request(path: string, token: string, body: unknown, signal: AbortSignal | undefined) {
  const response = await fetch('/api' + path, {
    method: body === undefined ? 'GET' : 'POST',
    headers: {
      Accept: 'application/json',
      ...(token ? { Authorization: `Bearer ${token}` } : {}),
      ...(body === undefined ? {} : { 'Content-Type': 'application/json' }),
    },
    body: body === undefined ? undefined : JSON.stringify(body),
    signal,
    cache: 'no-store',
  })
  if (!response.ok) {
    const error = await response.json().catch(() => null) as { message?: unknown } | null
    const retryAfter = Number(response.headers.get('Retry-After'))
    throw new ApiError(
      response.status,
      typeof error?.message === 'string' ? error.message : `Request failed (${response.status})`,
      Number.isFinite(retryAfter) ? retryAfter * 1000 : 0,
    )
  }
  return response
}

export function errorMessage(error: unknown) {
  return error instanceof Error ? error.message : 'An unexpected error occurred.'
}

export const money = (amount: number, currency = 'PKR') =>
  new Intl.NumberFormat('en-PK', { style: 'currency', currency }).format(amount / 100)
