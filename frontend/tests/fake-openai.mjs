import { createServer } from 'node:http'

/** A scripted stand-in for the OpenAI chat API, used only by the assistant browser scenario. */
export function startFakeOpenAi() {
  const requests = []
  const tool = (name, args) => ({ role: 'assistant', content: null, tool_calls: [{ id: 'call_' + name + requests.length, type: 'function', function: { name, arguments: JSON.stringify(args) } }] })
  const server = createServer((req, res) => {
    let raw = ''
    req.on('data', (chunk) => (raw += chunk))
    req.on('end', () => {
      const body = JSON.parse(raw || '{}')
      requests.push({ authorization: req.headers.authorization, model: body.model, toolNames: (body.tools ?? []).map((t) => t.function.name) })
      const messages = body.messages ?? []
      const last = messages[messages.length - 1] ?? {}
      const org = /workspace id is (\d+)/.exec(messages[0]?.content ?? '')?.[1]
      const lastUser = [...messages].map((m) => m.role).lastIndexOf('user')
      const tools = messages.slice(lastUser + 1).filter((m) => m.role === 'tool').length
      let message
      if (last.role === 'system' || String(last.content ?? '').startsWith('[App note]')) message = { role: 'assistant', content: '**FE** campaign ban gayi aur Active hai.' }
      else if (tools === 0) message = tool('find_api', { query: 'campaign create' })
      else if (tools === 1) message = tool('get_api', { path: '/api/v1/organizations/' + org + '/campaigns', query: { per_page: 5 } })
      else if (tools === 2) message = tool('change_api', { method: 'POST', path: '/api/v1/organizations/' + org + '/campaigns', summary: 'Create the FE campaign (Active, Manual dialing)', body: { code: 'FE', name: 'FE', kind: 'outreach', options: { dial_mode: 'Manual', requested_status: 'Active' } } })
      else message = { role: 'assistant', content: 'Main **FE** campaign bana dunga:\n- Naam: FE\n- Status: Active\n\nKripya Confirm karein.' }
      res.writeHead(200, { 'Content-Type': 'application/json' })
      res.end(JSON.stringify({ choices: [{ index: 0, message, finish_reason: 'stop' }] }))
    })
  })
  return new Promise((resolve) => server.listen(0, '127.0.0.1', () => resolve({ url: 'http://127.0.0.1:' + server.address().port, requests, close: () => server.close() })))
}
