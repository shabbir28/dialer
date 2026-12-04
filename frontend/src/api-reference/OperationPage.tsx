import { useState } from 'react'
import { ChevronLeft, ChevronRight, Copy, Tag } from 'lucide-react'
import { Link } from 'react-router-dom'
import { languages, sample, type KeyHeader, type Language } from './samples'
import { Pagination, usePaged } from '../Pagination'
import { bodyTemplate, resolve, type ApiDocument, type Entry, type Parameter } from './spec'

export type Credentials = { header: KeyHeader; key: string }
type Result = { status: number; time: string; duration: number; body: string }

export const methodLabel = (method: string) => (method === 'delete' ? 'DEL' : method.toUpperCase())
export const Method = ({ method }: { method: string }) => (
  <span className={'docs-method docs-method-' + method}>{methodLabel(method)}</span>
)
const tone = (status: string | number) => (String(status).startsWith('2') ? 'good' : 'bad')
const sections = [['path', 'Path Params'], ['query', 'Query Params'], ['header', 'Headers']] as const

export function OperationPage({ document, entry, previous, next, credentials, onCredentials, history, onResult }: {
  document: ApiDocument
  entry: Entry
  previous?: Entry
  next?: Entry
  credentials: Credentials
  onCredentials: (value: Credentials) => void
  history: Result[]
  onResult: (result: Result) => void
}) {
  const [values, setValues] = useState<Record<string, string>>({})
  const [body, setBody] = useState(() => bodyTemplate(document, entry))
  const [language, setLanguage] = useState<Language>('Shell')
  const [shown, setShown] = useState('')
  const [busy, setBusy] = useState(false)
  const [note, setNote] = useState('')
  const recent = usePaged(history, 5)

  let path = entry.path
  const query = new URLSearchParams()
  const headers: Record<string, string> = {}
  for (const parameter of entry.parameters) {
    const value = values[parameter.in + ':' + parameter.name]?.trim()
    if (!value) continue
    if (parameter.in === 'path') path = path.replace('{' + parameter.name + '}', encodeURIComponent(value))
    if (parameter.in === 'query') query.set(parameter.name, value)
    if (parameter.in === 'header') headers[parameter.name] = value
  }
  const relative = path + (query.size ? '?' + query.toString() : '')
  const url = window.location.origin + relative
  const code = sample(language, entry, url, body, credentials.header)
  const missing = entry.parameters.filter((p) => p.in === 'path' && !values['path:' + p.name]?.trim()).map((p) => p.name)
  const hasBody = !!entry.operation.requestBody?.content?.['application/json']
  const last = history[0]

  async function copy(text: string) {
    try {
      await navigator.clipboard.writeText(text)
      setNote('Copied')
    } catch {
      setNote('Copy unavailable')
    }
  }
  async function send() {
    if (missing.length) return setNote('Fill the required path parameter: ' + missing.join(', '))
    if (entry.auth === 'API key' && !credentials.key.trim()) return setNote('Enter an API key under Credentials first.')
    if (entry.method === 'delete' && !window.confirm('Send this DELETE request to your local API?')) return
    setBusy(true)
    setNote('')
    const started = performance.now()
    try {
      // Same-origin only, without browser cookies: the typed key is the sole credential.
      const response = await fetch(relative, {
        method: entry.method.toUpperCase(),
        credentials: 'omit',
        headers: {
          Accept: 'application/json',
          ...headers,
          ...(hasBody && body ? { 'Content-Type': 'application/json' } : {}),
          ...(entry.auth === 'API key'
            ? { [credentials.header]: (credentials.header === 'Authorization' ? 'Bearer ' : '') + credentials.key.trim() }
            : {}),
        },
        body: hasBody && body ? body : undefined,
      })
      let text = await response.text()
      try {
        text = JSON.stringify(JSON.parse(text), null, 2)
      } catch {
        // Keep a non-JSON body as received.
      }
      setShown('result')
      recent.setPage(1)
      onResult({ status: response.status, time: new Date().toLocaleTimeString(), duration: Math.round(performance.now() - started), body: text.slice(0, 20000) })
    } catch {
      setNote('The request could not reach the local API.')
    } finally {
      setBusy(false)
    }
  }

  const example = (status: string) => {
    const response = resolve(document, entry.operation.responses[status]!)
    const media = response.content?.['application/json']
    const content = media?.example ?? media?.schema
    return content === undefined ? 'No response body is documented.' : JSON.stringify(content, null, 2)
  }
  const field = (parameter: Parameter) => {
    const id = parameter.in + ':' + parameter.name
    const schema = parameter.schema ? resolve(document, parameter.schema) : undefined
    return (
      <div className="docs-param" key={id}>
        <div>
          <p><strong>{parameter.name}</strong> <span>{String(schema?.type ?? 'string')}</span> {parameter.required && <em>required</em>}</p>
          {parameter.description && <p className="docs-muted">{parameter.description}</p>}
        </div>
        <input aria-label={parameter.name} value={values[id] ?? ''} placeholder={schema?.default === undefined ? '' : String(schema.default)}
          onChange={(event) => setValues({ ...values, [id]: event.target.value })} />
      </div>
    )
  }

  return (
    <>
      <article className="docs-content">
        <div className="docs-crumbs">
          <span>{entry.auth === 'API key' ? 'Call-Control API' : 'Application API'}</span><ChevronRight size={12} aria-hidden="true" />
          <span>{entry.group}</span><Tag size={13} aria-hidden="true" />
          <button type="button" className="docs-button docs-push" onClick={() => void copy(
            '# ' + entry.title + '\n\n' + entry.method.toUpperCase() + ' ' + entry.path + '\n\n' + (entry.operation.description ?? '') + '\n\n```sh\n' + sample('Shell', entry, url, body, credentials.header) + '\n```')}>
            <Copy size={14} aria-hidden="true" /> Copy Page
          </button>
        </div>
        <h1>{entry.title}</h1>
        <p className="docs-url">
          <Method method={entry.method} />
          <code>{window.location.origin}{entry.path.split(/(\{[^}]+\})/).map((part, i) => part.startsWith('{') ? <mark key={i}>{part}</mark> : part)}</code>
        </p>
        <div className="docs-description">
          {entry.operation.description && <p>{entry.operation.description}</p>}
          <p>
            {entry.auth === 'API key' ? <>API key · {entry.permission}</> : entry.auth}
          </p>
        </div>

        <section>
          <h2>Recent Requests</h2>
          <div className="docs-table">
            <table>
              <thead><tr><th>Time</th><th>Status</th><th>Duration</th></tr></thead>
              <tbody>
                {history.length ? recent.rows.map((row, i) => (
                  <tr key={i}><td>{row.time}</td><td><span className={'docs-dot ' + tone(row.status)} />{row.status}</td><td>{row.duration} ms</td></tr>
                )) : <tr><td colSpan={3} className="docs-empty">Make a request to see history.</td></tr>}
              </tbody>
            </table>
            <Pagination {...recent.pager} records={history.length === 1 ? 'request in this visit' : 'requests in this visit'} />
          </div>
        </section>

        {sections.map(([place, label]) => {
          const list = entry.parameters.filter((p) => p.in === place)
          return list.length ? <section key={place}><h2>{label}</h2><div className="docs-params">{list.map(field)}</div></section> : null
        })}

        {hasBody && (
          <section>
            <h2>Body Params</h2>
            <textarea className="docs-body" aria-label="Request body" spellCheck={false} rows={Math.min(16, body.split('\n').length + 1)} value={body} onChange={(e) => setBody(e.target.value)} />
            <details>
              <summary>Request body schema</summary>
              <pre><code>{JSON.stringify(resolve(document, entry.operation.requestBody!.content!['application/json']!.schema ?? {}), null, 2)}</code></pre>
            </details>
          </section>
        )}

        <section>
          <h2>Responses</h2>
          <div className="docs-responses">
            {Object.entries(entry.operation.responses).map(([status, value]) => (
              <details key={status}>
                <summary>
                  <span><b><span className={'docs-dot ' + tone(status)} />{status}</b>{resolve(document, value).description}</span>
                  <ChevronRight size={16} aria-hidden="true" />
                </summary>
                <pre><code>{example(status)}</code></pre>
              </details>
            ))}
          </div>
        </section>

        <nav className="docs-pager" aria-label="Previous and next operation">
          {previous ? <Link to={'?operation=' + encodeURIComponent(previous.id)}><ChevronLeft size={16} aria-hidden="true" />{previous.title}</Link> : <span />}
          {next && <Link to={'?operation=' + encodeURIComponent(next.id)}>{next.title}<ChevronRight size={16} aria-hidden="true" /></Link>}
        </nav>
      </article>

      <aside className="docs-try" aria-label="Request console">
        <h2>Language</h2>
        <div className="docs-languages">
          {languages.map((name) => (
            <button type="button" key={name} aria-pressed={language === name} onClick={() => setLanguage(name)}>
              <span aria-hidden="true">{{ Shell: '$_', Node: 'JS', Ruby: 'rb', PHP: 'php', Python: 'py' }[name]}</span>{name}
            </button>
          ))}
        </div>

        {entry.auth === 'API key' && (
          <>
            <h2>Credentials</h2>
            <div className="docs-group">
              <select aria-label="Key header" value={credentials.header} onChange={(e) => onCredentials({ ...credentials, header: e.target.value as KeyHeader })}>
                <option value="X-API-Key">Header</option>
                <option value="Authorization">Bearer</option>
              </select>
              <input type="password" autoComplete="off" aria-label="API key" placeholder={credentials.header} value={credentials.key}
                onChange={(e) => onCredentials({ ...credentials, key: e.target.value })} />
            </div>
          </>
        )}

        <h2>URL</h2>
        <div className="docs-group"><span>Base URL</span><code>{window.location.origin}/api/v1</code></div>

        <div className="docs-panel">
          <header>{language === 'Shell' ? 'cURL' : language} Request</header>
          <pre className="docs-code" aria-label="Request example">
            {code.split('\n').map((line, i) => <code key={i}>{line || ' '}</code>)}
          </pre>
          <footer>
            <button type="button" className="docs-icon" aria-label="Copy request example" onClick={() => void copy(code)}><Copy size={15} aria-hidden="true" /></button>
            <small role="status">{note}</small>
            <button type="button" className="docs-primary" disabled={busy || entry.auth === 'Browser session'} onClick={() => void send()}>{busy ? 'Sending…' : 'Try It!'}</button>
          </footer>
        </div>

        <div className="docs-panel">
          <header>Response{shown === 'result' && last && <span><span className={'docs-dot ' + tone(last.status)} />{last.status}</span>}</header>
          {shown === 'result' && last ? <pre><code data-testid="response">{last.body || '(empty body)'}</code></pre>
            : shown ? <pre><code>{example(shown)}</code></pre>
            : <p>{entry.auth === 'Browser session'
              ? 'This operation uses your browser sign-in, so use it through the console. Examples are below.'
              : <>Click <b>Try It!</b> to start a request and see the response here, or choose an example:</>}</p>}
          <div className="docs-chips">
            {Object.keys(entry.operation.responses).map((status) => (
              <button type="button" key={status} aria-pressed={shown === status} onClick={() => setShown(status)}>
                <span className={'docs-dot ' + tone(status)} />{status}
              </button>
            ))}
          </div>
        </div>
      </aside>
    </>
  )
}
