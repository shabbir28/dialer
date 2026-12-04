import { Link } from 'react-router-dom'
import { Method } from './OperationPage'
import type { Entry } from './spec'

const responses = [
  ['200 / 201', 'The request succeeded, or a record was created.'],
  ['401', 'The key is missing, unknown, expired or revoked.'],
  ['403', 'The key or its owner does not have the required permission.'],
  ['404', 'The record does not exist in the organization of this key.'],
  ['409', 'The request conflicts with the current state of a record.'],
  ['422', 'A parameter or body field failed validation.'],
]
const base = () => window.location.origin + '/api/v1/call-control'
const Sample = ({ children }: { children: string }) => <pre><code>{children}</code></pre>
const CreateKey = () => <Link to="/admin/api-keys?create=1">Create key</Link>

export function GettingStarted({ endpoints }: { endpoints: Entry[] }) {
  return (
    <article className="docs-content docs-guide">
      <div className="docs-crumbs"><span>Documentation</span></div>
      <h1>Getting Started</h1>
      <p>
        Connect your own application to this dialer with an API key. This local lab returns synthetic and locally saved
        records. It does not place or control live calls.
      </p>
      <h2>Base URL</h2>
      <Sample>{base()}</Sample>
      <h2>Your first request</h2>
      <ol>
        <li><CreateKey />, enter a name, choose a lifetime of 1 to 30 days and select the operations. The secret is shown only once.</li>
        <li>Send the key in a request header. See <Link to="?doc=authentication">Authentication</Link>.</li>
        <li><code>/calls</code> lists active calls and needs <code>calls:read</code>. <code>/cdr</code> lists call history and needs <code>cdr:read</code>.</li>
      </ol>
      <Sample>{"curl '" + base() + "/calls?per_page=25' \\\n  --header 'Accept: application/json' \\\n  --header 'X-API-Key: YOUR_API_KEY'"}</Sample>
      <h2>Pagination</h2>
      <p>Lists accept <code>page</code> and <code>per_page</code> (1 to 100, default 25).</p>
      <h2>Endpoints and permissions ({endpoints.length})</h2>
      <ul className="docs-endpoints">
        {endpoints.map((entry) => (
          <li key={entry.id}>
            <Method method={entry.method} />
            <Link to={'?operation=' + encodeURIComponent(entry.id)}>{entry.path}</Link>
            <code>{entry.permission}</code>
          </li>
        ))}
      </ul>
    </article>
  )
}

export function Authentication() {
  return (
    <article className="docs-content docs-guide">
      <div className="docs-crumbs"><span>Documentation</span></div>
      <h1>Authentication</h1>
      <p>Each API key belongs to one organization and carries only the operations selected for it. <CreateKey />.</p>
      <h2>Headers</h2>
      <p>Send the key from your server in one of these headers.</p>
      <Sample>{'X-API-Key: YOUR_API_KEY\nAuthorization: Bearer YOUR_API_KEY'}</Sample>
      <h2>Response codes</h2>
      <div className="docs-table">
        <table>
          <thead><tr><th>Status</th><th>Meaning</th></tr></thead>
          <tbody>{responses.map(([code, meaning]) => <tr key={code}><td><code>{code}</code></td><td>{meaning}</td></tr>)}</tbody>
        </table>
      </div>
      <h2>Errors</h2>
      <p>Errors use this shape. Quote the request ID when you troubleshoot.</p>
      <Sample>{'{\n  "error": { "code": "unauthenticated", "message": "Unauthorized" },\n  "meta": { "request_id": "..." }\n}'}</Sample>
      <h2>Browser sessions</h2>
      <p>Application API operations use sign-in cookies instead of a key. Their writes and protected previews also need the session’s XSRF token.</p>
    </article>
  )
}
