export interface Envelope<T> {
  data: T
  meta: { request_id: string; page?: number; per_page?: number; total?: number; [field: string]: unknown }
}

export class ApiError extends Error {
  readonly status: number
  readonly requestId: string | null
  readonly fields: Record<string, string>
  constructor(
    status: number,
    message: string,
    requestId: string | null = null,
    fields: Record<string, string> = {},
  ) {
    super(message)
    this.status = status
    this.requestId = requestId
    this.fields = fields
  }
}

export function csrfHeader(cookie: string): string | null {
  const value = cookie
    .split(';')
    .map((part) => part.trim())
    .find((part) => part.startsWith('XSRF-TOKEN='))
    ?.slice(11)
  if (!value) return null
  try {
    return decodeURIComponent(value)
  } catch {
    return null
  }
}

export function allowsWorkspaceOrigin(address: Pick<Location, 'hostname' | 'origin' | 'protocol'>, publicDemoOrigins?: string) {
  return ['127.0.0.1', 'localhost', '[::1]'].includes(address.hostname) ||
    (address.protocol === 'https:' && publicDemoOrigins?.split(',').includes(address.origin) === true)
}

type EarlyRequests = Record<string, { at: number; response: Promise<Response | null> }>

/** The answer to a request the page started before the app had loaded (see index.html); used once, and only while fresh. */
function takeEarlyResponse(path: string): Promise<Response | null> | null {
  const early = (globalThis as unknown as { __earlyRequests?: EarlyRequests }).__earlyRequests
  const found = early?.[path]
  if (!early || !found) return null
  delete early[path]
  return Date.now() - found.at < 30_000 ? found.response : null
}

export async function apiRequest<T>(path: string, options: RequestInit = {}, timeoutMs = 15000): Promise<Envelope<T>> {
  const resource = path.split('?', 1)[0] ?? ''
  if (
    !/^\/api\/v1\/(?:[a-z0-9_-]+\/)*[a-z0-9_-]+(?:\.json)?$/i.test(resource) ||
    path.includes('#') ||
    !allowsWorkspaceOrigin(location, import.meta.env?.VITE_PUBLIC_DEMO_ORIGIN)
  ) {
    throw new ApiError(0, 'Open the workspace at its configured address.')
  }
  const method = (options.method ?? 'GET').toUpperCase()
  const headers = new Headers(options.headers)
  headers.set('Accept', 'application/json')
  headers.set('X-Requested-With', 'XMLHttpRequest')
  if (options.body && !(options.body instanceof FormData)) headers.set('Content-Type', 'application/json')
  if (!['GET', 'HEAD'].includes(method)) {
    const token = csrfHeader(document.cookie)
    if (!token) throw new ApiError(419, 'Your secure session needs to be refreshed.')
    headers.set('X-XSRF-TOKEN', token)
  }
  const timeout = AbortSignal.timeout(timeoutMs)
  const signal = options.signal ? AbortSignal.any([options.signal, timeout]) : timeout
  const early = method === 'GET' && !options.signal ? await takeEarlyResponse(path) : null
  const response = early ?? await fetch(path, {
    ...options,
    method,
    headers,
    cache: 'no-store',
    mode: 'same-origin',
    credentials: 'same-origin',
    redirect: 'error',
    signal,
  })
  const id = response.headers.get('X-Request-ID')
  let body = null
  if (response.headers.get('Content-Type')?.toLowerCase().includes('application/json')) {
    try {
      const json = await response.json()
      if (json && typeof json === 'object' && !Array.isArray(json)) body = json
    } catch (error) {
      if (signal.aborted) throw error
    }
  }
  if (!response.ok) {
    if (response.status === 403 && body?.error?.code === 'ip_not_allowed') {
      window.dispatchEvent(new Event('workspace:network-denied'))
      throw new ApiError(403, 'This IP address is not on the access list.', id)
    }
    if (response.status === 401 && typeof window !== 'undefined') {
      // An administrator ended this session on purpose: keep who did it so the sign-in page can say so.
      if (body?.error?.code === 'signed_out_by_admin' && typeof body.error.message === 'string')
        try { sessionStorage.setItem('dialvora.signed-out', JSON.stringify({ message: body.error.message.slice(0, 120), at: Date.now() })) } catch { /* private mode */ }
      window.dispatchEvent(new Event('workspace:unauthenticated'))
    }
    const messages: Record<number, string> = {
      401: 'Sign in to continue.',
      403: 'You do not have permission for this action.',
      404: 'This resource is unavailable.',
      409: 'The resource changed or conflicts with another record.',
      419: 'Your secure session has expired. Sign in again.',
      422: 'Check the supplied values and try again.',
      429: 'Too many requests. Wait before trying again.',
      503: 'The local service is unavailable.',
    }
    const fields: Record<string, string> = {}
    if (response.status === 422 && body?.error?.details && typeof body.error.details === 'object') {
      for (const [key, value] of Object.entries(body.error.details)) {
        if (/^(?:(?:fields|profile|access)\.)?[a-z_][a-z0-9_]{0,63}$/.test(key) && Array.isArray(value) && typeof value[0] === 'string')
          fields[key] = value[0].slice(0, 240)
      }
    }
    throw new ApiError(
      response.status,
      messages[response.status] ?? 'The local service could not complete this request.',
      id,
      fields,
    )
  }
  if (!body || !('data' in body) || typeof body.meta?.request_id !== 'string' || id !== body.meta.request_id)
    throw new ApiError(0, 'The local service returned an unexpected response.', id)
  return body as Envelope<T>
}

export async function initializeCsrf(signal?: AbortSignal): Promise<void> {
  await apiRequest('/api/v1/auth/csrf', { signal })
}
