export type Value = Record<string, unknown>
export type Parameter = { $ref?: string; name: string; in: string; required?: boolean; description?: string; schema?: Value }
export type Media = { schema?: Value; example?: unknown }
export type ResponseDoc = { $ref?: string; description?: string; content?: Record<string, Media> }
export type Operation = {
  operationId?: string
  summary?: string
  description?: string
  tags?: string[]
  parameters?: Parameter[]
  security?: Record<string, string[]>[]
  'x-key-permission'?: string
  requestBody?: { content?: Record<string, Media> }
  responses: Record<string, ResponseDoc>
}
const methods = ['get', 'post', 'put', 'patch', 'delete'] as const
export type Method = (typeof methods)[number]
export type ApiDocument = {
  openapi: string
  info: { title: string; version: string }
  paths: Record<string, { parameters?: Parameter[] } & Partial<Record<Method, Operation>>>
  components: Record<string, Record<string, unknown>>
}
export type Auth = 'API key' | 'Browser session' | 'Public'
export type Entry = {
  id: string
  method: Method
  path: string
  title: string
  group: string
  auth: Auth
  permission?: string
  operation: Operation
  parameters: Parameter[]
}
export const specPath = '/api/v1/openapi.json'

export function resolve<T>(document: ApiDocument, value: T): T {
  const parts = (value as { $ref?: string }).$ref?.split('/')
  if (parts?.length !== 4 || parts[0] !== '#' || parts[1] !== 'components') return value
  return (document.components[parts[2]!]?.[parts[3]!] as T | undefined) ?? value
}

const keyGroups: Record<string, string> = {
  calls: 'Calls', cdr: 'CDR', queues: 'Queues', conferences: 'Conferences', leads: 'Leads', campaigns: 'Campaigns',
  lists: 'Lists', users: 'Users', groups: 'User groups', extensions: 'Extensions', ivr: 'IVR',
  recordings: 'Recordings', voicemails: 'Voicemails', dids: 'DIDs', moxml: 'MoXML', events: 'Inbound events',
}
export const keyGroupOrder = Object.values(keyGroups)

function authentication(operation: Operation): Auth {
  if (operation.security?.some((r) => r.TenantClientToken || r.ClientKeyHeader)) return 'API key'
  if (operation.security?.some((r) => r.WorkspaceSession)) return 'Browser session'
  return 'Public'
}

function groupName(path: string, operation: Operation) {
  const key = keyGroups[operation['x-key-permission']?.split(':')[0] ?? '']
  if (key) return key
  const tag = operation.tags?.[0]
  if (tag) return tag
  const parts = path.replace(/^\/api\/v1\//, '').split('/')
  const name = (parts[0] === 'organizations' && parts[2] ? parts[2] : parts[0]!).replace(/[-_.]/g, ' ')
  return name.charAt(0).toUpperCase() + name.slice(1)
}

export function operationList(document: ApiDocument): Entry[] {
  return Object.entries(document.paths).flatMap(([path, item]) =>
    methods.flatMap((method) => {
      const operation = item[method]
      if (!operation) return []
      const parameters = new Map(
        [...(item.parameters ?? []), ...(operation.parameters ?? [])]
          .map((p) => resolve(document, p))
          .filter((p) => p.name)
          .map((p) => [p.in + ':' + p.name, p]),
      )
      for (const [, name] of path.matchAll(/\{([^}]+)\}/g))
        if (!parameters.has('path:' + name)) parameters.set('path:' + name, { name: name!, in: 'path', required: true })
      return [{
        id: operation.operationId ?? method + '-' + path,
        method,
        path,
        title: operation.summary ?? path,
        group: groupName(path, operation),
        auth: authentication(operation),
        permission: operation['x-key-permission'],
        operation,
        parameters: [...parameters.values()],
      }]
    }),
  )
}

// A starting point for the body editor: the documented example, otherwise the required fields of the schema.
export function bodyTemplate(document: ApiDocument, entry: Entry): string {
  const media = entry.operation.requestBody?.content?.['application/json']
  if (!media) return ''
  if (media.example !== undefined) return JSON.stringify(media.example, null, 2)
  const schema = media.schema ? resolve(document, media.schema) : undefined
  const properties = (schema?.properties ?? {}) as Record<string, Value>
  const required = (schema?.required ?? []) as string[]
  const empty: Record<string, unknown> = { string: '', integer: 0, number: 0, boolean: false, array: [], object: {} }
  return JSON.stringify(
    Object.fromEntries(required.map((name) => {
      const property = resolve(document, properties[name] ?? {})
      const options = property.enum as unknown[] | undefined
      return [name, options?.[0] ?? empty[String(property.type)] ?? null]
    })),
    null,
    2,
  )
}
