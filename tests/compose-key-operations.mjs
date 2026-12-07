import { addControlOperations } from './key-control-operations.mjs'

/** Publish key-authenticated variants of the existing organization resources. */
export function addKeyOperations(document) {
  const root = '/api/v1/organizations/{organization}/'
  const publicPath = '/api/v1/call-control/'
  function add(method, path, source, scope, summary) {
    const item = document.paths[root + source]
    const op = structuredClone(item[method])
    const parameters = [...structuredClone(item.parameters ?? []), ...(op.parameters ?? [])]
    op.parameters = parameters.filter(
      (p) => !['organization', 'kind'].includes(p.name) && !p.$ref?.includes('Xsrf'),
    )
    op.operationId =
      'key' +
      (method + '/' + path)
        .replace(/[{}]/g, '')
        .split(/[/-]/)
        .map((x) => x[0].toUpperCase() + x.slice(1))
        .join('')
    op.summary = summary
    op.tags = ['API key operations']
    op['x-key-permission'] = scope
    op.security = [{ TenantClientToken: [] }, { ClientKeyHeader: [] }]
    delete op.responses['419']
    op.responses['403'] ??= { $ref: '#/components/responses/WorkspaceError403' }
    ;(document.paths[publicPath + path] ??= {})[method] = op
    return op
  }
  for (const [method, operation] of Object.entries({
    get: 'read',
    post: 'create',
    patch: 'update',
    delete: 'delete',
  })) {
    const item = ['delete', 'patch'].includes(method)
    for (const [resource, source, id] of [
      ['lists', 'lead-lists', 'list'],
      ['campaigns', 'campaigns', 'record'],
      ['extensions', 'carrier-assets', 'record'],
      ['conferences', 'configuration/{kind}', 'record'],
      ['lists/{list}/leads', 'lead-lists/{list}/records', 'lead'],
      ['leads', 'lead-lists/{list}/records', 'lead'],
    ]) {
      const suffix = item ? '/{' + id + '}' : ''
      const key = resource.endsWith('leads') ? 'leads' : resource
      const op = add(
        method,
        resource + suffix,
        source + suffix,
        key + ':' + operation,
        operation + ' local ' + key,
      )
      op.parameters = op.parameters.filter(
        (p) => p.in !== 'path' || (resource + suffix).includes('{' + p.name + '}'),
      )
      if (method === 'post' && resource === 'extensions')
        op.requestBody.content['application/json'].schema.properties.kind.enum = ['endpoint']
      if (method === 'post' && resource === 'lists')
        delete op.requestBody.content['application/json'].schema.properties.settings
      if (method === 'post' && resource === 'leads') {
        const schema = op.requestBody.content['application/json'].schema
        schema.required.push('list_id')
        schema.properties.list_id = { type: 'integer', minimum: 1 }
      }
    }
  }
  const show = add('get', 'leads/{lead}', 'calls/{call}', 'leads:read', 'Read one local lead')
  for (const p of show.parameters) if (p.name === 'call') p.name = 'lead'
  show.responses['200'].content['application/json'].schema.properties.data = {
    $ref: '#/components/schemas/LeadRecord',
  }
  for (const feature of ['calls', 'cdr']) {
    const label = feature === 'calls' ? 'active synthetic calls' : 'synthetic call history'
    add('get', feature, 'calls', feature + ':read', 'List ' + label)
    const inspect = add('get', feature + '/{call}', 'calls/{call}', feature + ':read', 'Inspect ' + label)
    for (const p of inspect.parameters) {
      if (p.name === 'call') {
        p.description = 'The call id or its correlation id (the provider call uuid).'
        p.schema = { type: 'string', pattern: '^[A-Za-z0-9._:-]{1,120}$' }
      }
    }
  }
  add('get', 'ivr', 'inbound/flows', 'ivr:read', 'Read local IVR menus')
  add('post', 'ivr', 'inbound/flows', 'ivr:create', 'Create a local IVR draft')
  add('patch', 'ivr/{flow}', 'inbound/flows/{flow}', 'ivr:update', 'Update a local IVR draft')
  add('get', 'queues', 'inbound/destinations', 'queues:read', 'List local queues')
  const queue = add('post', 'queues', 'inbound/destinations', 'queues:create', 'Register a local queue')
  const input = queue.requestBody.content['application/json']
  if (input.schema.$ref)
    input.schema = structuredClone(document.components.schemas[input.schema.$ref.split('/').pop()])
  input.schema.properties.kind.enum = ['queue']
  delete input.schema.properties.settings
  for(const [verb,grant] of Object.entries({get:'read',post:'create',patch:'update',delete:'delete'})) {
    const suffix=['patch','delete'].includes(verb)?'/{team}':''
    add(verb,'user-groups'+suffix,'teams'+suffix,'groups:'+grant,grant+' an organization user group')
  }
  add('get','users','memberships','users:read','List users in the key organization')
  for(const [verb,grant] of [['get','read'],['put','update']]) {
    const op=add(verb,'queues/{record}/settings','inbound/destinations/{record}/settings','queues:'+grant,grant+' queue settings')
    const response=op.responses['200'].content['application/json'].schema.properties.data
    response.properties.kind.enum=['queue']
    response.properties.settings={$ref:'#/components/schemas/QueuePreferences'}
    if(verb==='put') op.requestBody.content['application/json'].schema.properties.settings={$ref:'#/components/schemas/QueuePreferences'}
  }
  add('get', 'user-groups/{team}', 'teams/{team}', 'groups:read', 'Get user group')
  add('get', 'users/{member}', 'memberships/{member}', 'users:read', 'Get user')
  add('post', 'users', 'memberships', 'users:create', 'Add an existing active user to the key organization')
  add('patch', 'users/{member}', 'memberships/{member}', 'users:update', 'Update a user in the key organization')
  add('delete', 'users/{member}', 'memberships/{member}', 'users:delete', 'Remove a user from the key organization')
  addControlOperations(document, { publicPath })
}
