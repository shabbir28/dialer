/** OpenAPI for the call-control operations that mirror the reference service. Routes live in backend/routes/key-operations.php. */
const ref = (name) => ({ $ref: '#/components/schemas/' + name })
const str = (extra = {}) => ({ type: 'string', ...extra })
const int = (extra = {}) => ({ type: 'integer', minimum: 1, ...extra })
const number = { type: 'string', pattern: '^(?:\\+?[0-9*#]{1,24}|[A-Za-z0-9_.-]{1,64})$' }
const callRef = { type: 'string', pattern: '^[A-Za-z0-9._:-]{1,120}$' }
const object = { type: 'object', additionalProperties: true }
const listOf = (items = object) => ({ type: 'array', items })
const headers = { 'X-Request-ID': { $ref: '#/components/headers/RequestId' } }

const envelope = (data) => ({
  type: 'object', additionalProperties: false, required: ['data', 'meta'],
  properties: { data, meta: ref('Meta') },
})
const pageEnvelope = (items = object) => ({
  type: 'object', additionalProperties: false, required: ['data', 'meta'],
  properties: { data: listOf(items), meta: ref('PageMeta') },
})
const json = (schema, description = 'Success') => ({ description, headers, content: { 'application/json': { schema } } })
const audio = {
  description: 'Synthetic silent audio. No call audio is stored in the lab.',
  headers: { ...headers, 'X-Synthetic-Audio': { schema: { type: 'string' } } },
  content: { 'audio/wav': { schema: { type: 'string', format: 'binary' } } },
}

export const controlSchemas = {
  ControlAction: {
    type: 'object', additionalProperties: false,
    required: ['id', 'operation', 'mode', 'accepted', 'dispatched', 'provider_ref', 'eligibility', 'call_id', 'correlation_id', 'parameters', 'recorded_at'],
    properties: {
      id: int(), operation: str(), mode: { enum: ['simulation', 'live'], description: 'live only when the call server accepted a click-to-call to a listed lab number.' }, accepted: { type: 'boolean' },
      dispatched: { type: 'boolean', description: 'True only when a real call was handed to the call server.' },
      provider_ref: str(),
      eligibility: {
        type: ['object', 'null'], additionalProperties: false, required: ['eligible', 'reason', 'subject_known'],
        description: 'Present for originate and click-to-call. Suppressed, revoked or expired subjects are refused with 422.',
        properties: { eligible: { type: 'boolean' }, reason: str(), subject_known: { type: 'boolean' } },
      },
      call_id: { type: ['integer', 'null'] }, correlation_id: { type: ['string', 'null'] },
      parameters: object, recorded_at: str({ format: 'date-time' }),
    },
  },
}

/** Request fields: a bare value is required; a trailing ? marks it optional. */
const bodies = {
  hangup: { cause: [{ enum: ['normal', 'busy', 'rejected'] }] },
  transfer: { destination: number },
  bridge: { with_call: callRef },
  'transfer-to-queue': { queue_id: int() },
  'transfer-to-agent': { agent_id: int() },
  'join-conference': { conference_id: int() },
  disposition: { disposition: str({ maxLength: 64 }), 'notes?': { type: ['string', 'null'], maxLength: 500 } },
  originate: { destination: number, 'caller_id?': { ...number, type: ['string', 'null'] }, 'campaign_id?': int() },
  'click-to-call': { agent_id: int(), destination: number, 'extension?': str({ pattern: '^[0-9]{2,8}$' }) },
  dial: { number, 'timeout?': { type: 'integer', minimum: 5, maximum: 120 } },
  record: { 'max_seconds?': { type: 'integer', minimum: 1, maximum: 3600 }, 'transcribe?': { type: 'boolean' } },
  play: { audio_id: int() },
  refer: { to: number },
  gather: { 'digits?': { type: 'integer', minimum: 1, maximum: 20 }, 'timeout?': { type: 'integer', minimum: 1, maximum: 60 }, 'prompt?': str({ maxLength: 200 }) },
  say: { text: str({ maxLength: 500 }), 'voice?': { enum: ['female', 'male'] } },
  reject: { 'reason?': { enum: ['busy', 'declined'] } },
  'amd-verdict': { verdict: { enum: ['human', 'machine', 'unknown'] } },
  'member-action': { member: str({ pattern: '^[A-Za-z0-9._:-]{1,64}$' }), action: { enum: ['mute', 'unmute', 'kick'] } },
}
bodies.hangup = { 'cause?': { enum: ['normal', 'busy', 'rejected'] } }

function body(fields, extra = {}) {
  const properties = {}
  const required = []
  for (const [name, schema] of Object.entries(fields)) {
    const optional = name.endsWith('?')
    properties[name.replace('?', '')] = schema
    if (!optional) required.push(name)
  }
  return { required: true, content: { 'application/json': { schema: { type: 'object', additionalProperties: false, ...(required.length ? { required } : {}), properties, ...extra } } } }
}

const idParam = (name) => ({ name, in: 'path', required: true, schema: int({ format: 'int64' }) })
const callParam = { name: 'call', in: 'path', required: true, description: 'The call id or its correlation id (the provider call uuid).', schema: callRef }
const paging = [{ $ref: '#/components/parameters/Page' }, { $ref: '#/components/parameters/PerPage' }]

/** Adds every operation in the table; `add` is the helper from compose-key-operations.mjs. */
export function addControlOperations(document, { publicPath }) {
  Object.assign(document.components.schemas, controlSchemas)
  function put(method, path, scope, summary, { params = [], query = [], request, responses, description } = {}) {
    const op = {
      tags: ['API key operations'],
      summary,
      ...(description ? { description } : {}),
      operationId: 'key' + (method + '/' + path).replace(/[{}]/g, '').split(/[/-]/).map((x) => x[0].toUpperCase() + x.slice(1)).join(''),
      parameters: [...params, ...query, { $ref: '#/components/parameters/RequestId' }],
      ...(request ? { requestBody: request } : {}),
      responses: {
        ...responses,
        401: { $ref: '#/components/responses/WorkspaceError401' },
        403: { $ref: '#/components/responses/WorkspaceError403' },
        404: { $ref: '#/components/responses/WorkspaceError404' },
        ...(request || query.length || path.includes('{') ? { 422: { $ref: '#/components/responses/WorkspaceError422' } } : {}),
      },
      security: [{ TenantClientToken: [] }, { ClientKeyHeader: [] }],
      'x-key-permission': scope,
    }
    ;(document.paths[publicPath + path] ??= {})[method] = op
  }
  const one = (schema = object) => ({ 200: json(envelope(schema)) })
  const many = (schema = object) => ({ 200: json(envelope(listOf(schema))) })
  const page = (schema = object) => ({ 200: json(pageEnvelope(schema)) })

  put('get', 'calls/live', 'calls:read', 'List live channels', { responses: many() })

  const actions = {
    hangup: ['Hang up', 'calls:actions'], hold: ['Hold', 'calls:actions'], unhold: ['Unhold', 'calls:actions'], park: ['Park', 'calls:actions'],
    unbridge: ['Unbridge', 'calls:actions'], unpark: ['Unpark', 'calls:actions'], transfer: ['Transfer', 'calls:actions'],
    bridge: ['Bridge', 'calls:actions'], 'transfer-to-queue': ['Transfer to queue', 'calls:actions'], 'transfer-to-agent': ['Transfer to agent', 'calls:actions'],
    'join-conference': ['Join conference', 'calls:actions'], disposition: ['Disposition the call', 'calls:actions'],
    'start-recording': ['Start recording', 'calls:actions'], 'stop-recording': ['Stop recording', 'calls:actions'],
    'pause-recording': ['Pause recording', 'calls:actions'], 'resume-recording': ['Resume recording', 'calls:actions'],
    dial: ['Dial', 'moxml:control'], answer: ['Answer', 'moxml:control'], record: ['Record', 'moxml:control'], play: ['Play Audio', 'moxml:control'],
    leave: ['Leave', 'moxml:control'], refer: ['Refer', 'moxml:control'], gather: ['Gather', 'moxml:control'], say: ['Say', 'moxml:control'], reject: ['Reject', 'moxml:control'],
    'amd-verdict': ['Force the answering-machine verdict', 'calls:actions'],
  }
  const note = 'Simulation only: the request is validated, checked against this organization and recorded. No telephony provider is contacted.'
  for (const [name, [summary, scope]] of Object.entries(actions)) {
    put('post', 'calls/{call}/' + name, scope, summary, {
      params: [callParam], description: note,
      request: bodies[name] ? body(bodies[name]) : { required: false, content: { 'application/json': { schema: { type: 'object', additionalProperties: false, properties: {} } } } },
      responses: one(ref('ControlAction')),
    })
  }
  put('post', 'calls/originate', 'calls:originate', 'Originate a call', { description: note, request: body(bodies.originate), responses: one(ref('ControlAction')) })
  put('post', 'click-to-call', 'calls:originate', 'Click-to-call', { description: note, request: body(bodies['click-to-call']), responses: one(ref('ControlAction')) })

  const room = idParam('record')
  put('get', 'conferences/{record}', 'conferences:read', 'Get room', { params: [room], responses: one() })
  put('get', 'conferences/{record}/members', 'conferences:read', 'Live roster', { params: [room], responses: many(), description: 'Lists observed participants. With no provider connected the roster is empty.' })
  put('post', 'conferences/{record}/members/member-action', 'conferences:members', 'Member action', { params: [room], description: note, request: body(bodies['member-action']), responses: one(ref('ControlAction')) })
  put('post', 'conferences/{record}/kick-all', 'conferences:members', 'Kick everyone', {
    params: [room], description: note, request: { required: false, content: { 'application/json': { schema: { type: 'object', additionalProperties: false, properties: {} } } } }, responses: one(ref('ControlAction')),
  })

  put('get', 'recordings', 'recordings:read', 'List recordings', { query: paging, responses: page() })
  put('get', 'recordings/{recording}/download', 'recordings:read', 'Download a recording', { params: [idParam('recording')], responses: { 200: audio } })
  put('get', 'recordings/by-call/{call}/download', 'recordings:read', 'Download a recording by call_uuid', { params: [callParam], responses: { 200: audio } })

  put('get', 'voicemails', 'voicemails:read', 'List voicemails', { query: paging, responses: page() })
  put('get', 'voicemails/{record}/download', 'voicemails:read', 'Download a voicemail', { params: [idParam('record')], responses: { 200: audio } })
  put('patch', 'voicemails/{record}', 'voicemails:update', 'Update voicemail status', { params: [idParam('record')], request: body({ state: { enum: ['Heard', 'Unheard'] } }), responses: one() })
  put('delete', 'voicemails/{record}', 'voicemails:delete', 'Delete a voicemail', { params: [idParam('record')], responses: one() })

  put('get', 'dids', 'dids:read', 'List DIDs and voice config', { query: paging, responses: page() })
  put('get', 'dids/{record}', 'dids:read', "Get one DID's voice config", { params: [idParam('record')], responses: one() })
  const url = { type: ['string', 'null'], format: 'uri', pattern: '^https://', maxLength: 300 }
  put('patch', 'dids/{record}', 'dids:update', 'Update DID voice config', {
    params: [idParam('record')], description: 'Stores the addresses only. No request is sent to them while only mock mode exists.',
    request: body({ 'voice_url?': url, 'voice_method?': { enum: ['GET', 'POST'] }, 'status_callback_url?': url }), responses: one(),
  })

  const events = { enum: ['call.started', 'call.answered', 'call.updated', 'call.ended'] }
  put('get', 'inbound-event-push', 'events:subscribe', 'Get inbound event config', { responses: one() })
  put('put', 'inbound-event-push', 'events:subscribe', 'Upsert inbound event config', {
    description: 'Stores the address and a signing secret (encrypted, never returned). Nothing is delivered while only mock mode exists.',
    request: body({ url: { ...url, type: 'string' }, events: { type: 'array', minItems: 1, maxItems: 4, uniqueItems: true, items: events }, 'enabled?': { type: 'boolean' }, 'secret?': str({ minLength: 12, maxLength: 64 }) }),
    responses: one(),
  })
  put('get', 'inbound-events', 'events:subscribe', 'Poll inbound events', {
    description: 'Cursor poll. Pass next_cursor from the previous answer as cursor.',
    query: [
      { name: 'cursor', in: 'query', schema: str({ pattern: '^[0-9T:.+Z-]{10,40}\\|[A-Za-z0-9._:-]{1,120}$' }) },
      { name: 'limit', in: 'query', schema: { type: 'integer', minimum: 1, maximum: 100, default: 50 } },
    ],
    responses: one({ type: 'object', additionalProperties: false, required: ['events', 'next_cursor'], properties: { events: listOf(), next_cursor: { type: ['string', 'null'] } } }),
  })
  put('get', 'inbound-events-ws', 'events:subscribe', 'Live inbound events (WebSocket)', { description: 'Describes the private Reverb channel. Connect with Laravel Echo.', responses: one() })
  put('post', 'inbound-events-ws/auth', 'events:subscribe', 'Sign the live event channel', {
    description: 'Returns the Reverb channel signature for the private organization channel. The channel name must match the one the stream route returns.',
    request: body({ channel_name: str(), socket_id: str() }),
    responses: { ...one(), 409: { $ref: '#/components/responses/WorkspaceError409' } },
  })

  put('get', 'campaigns/{record}', 'campaigns:read', 'Get campaign', { params: [idParam('record')], responses: one() })
  put('get', 'lists/{list}', 'lists:read', 'Get list', { params: [idParam('list')], responses: one() })
  put('get', 'extensions/{record}', 'extensions:read', 'Get extension', { params: [idParam('record')], responses: one() })

  put('get', 'queues/{record}', 'queues:read', 'Get queue', { params: [idParam('record')], responses: one() })
  put('patch', 'queues/{record}', 'queues:update', 'Update queue', { params: [idParam('record')], request: body({ 'name?': str({ maxLength: 100 }), 'code?': str({ pattern: '^[a-z][a-z0-9_-]{0,47}$' }) }), responses: one() })
  put('delete', 'queues/{record}', 'queues:delete', 'Delete queue', { params: [idParam('record')], responses: one() })
  put('get', 'queues/{record}/waiting', 'queues:read', 'List callers waiting', { params: [idParam('record')], responses: many() })
  put('get', 'queues/{record}/members', 'queues:read', 'List queue members', { params: [idParam('record')], responses: many() })
  put('put', 'queues/{record}/members', 'queues:update', 'Replace queue members', {
    params: [idParam('record')], request: body({ agent_ids: { type: 'array', maxItems: 100, uniqueItems: true, items: int() } }), responses: one(),
  })

  put('get', 'ivr/{flow}', 'ivr:read', 'Get IVR menu', { params: [idParam('flow')], responses: one() })
  put('delete', 'ivr/{flow}', 'ivr:delete', 'Delete IVR menu', { params: [idParam('flow')], responses: one() })
  put('get', 'ivr/{flow}/actions', 'ivr:read', 'List IVR actions', { params: [idParam('flow')], responses: one() })
  const key = str({ pattern: '^[a-z][a-z0-9_-]{0,47}$' })
  put('put', 'ivr/{flow}/actions', 'ivr:update', 'Replace IVR actions', {
    params: [idParam('flow')],
    request: body({
      actions: { type: 'array', maxItems: 10, items: { type: 'object', additionalProperties: false, required: ['digit', 'to'], properties: { digit: str({ pattern: '^[0-9]$' }), to: key } } },
      'fallback?': { ...key, type: ['string', 'null'] },
    }),
    responses: one(),
  })

  put('post', 'leads/lookup', 'leads:read', 'Look up many leads', {
    description: 'Matches phone numbers against saved lead phone_number values in this organization.',
    request: body({ phone_numbers: { type: 'array', minItems: 1, maxItems: 100, uniqueItems: true, items: str({ pattern: '^\\+?[0-9]{3,20}$' }) } }),
    responses: one({ type: 'object', additionalProperties: false, required: ['matches', 'not_found'], properties: { matches: listOf(), not_found: listOf(str()) } }),
  })
}
