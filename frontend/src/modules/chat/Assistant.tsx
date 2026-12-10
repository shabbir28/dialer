import { Fragment, useEffect, useMemo, useRef, useState, type FormEvent, type KeyboardEvent, type ReactNode } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { ArrowUp, Check, Plus, Sparkles, Trash2, X } from 'lucide-react'
import { apiRequest } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'
import { ErrorState, Skeleton } from '../../ui'
import type { ChatAction, ChatItem, Conversation, ConversationList, Turn } from './types'
import './chat.css'

const SUGGESTIONS = [
  'Meri saari campaigns dikhao',
  'Aaj ka summary batao',
  'FE naam ki campaign bana do',
  'Ali ko agent bana do aur FE campaign assign karo',
]

/** Plain text with **bold**, `code` and "- " lists. Nothing is rendered as HTML. */
function Rich({ text }: { text: string }) {
  const inline = (line: string): ReactNode[] =>
    line.split(/(\*\*[^*]+\*\*|`[^`]+`)/g).map((part, index) =>
      part.startsWith('**') && part.endsWith('**') && part.length > 4 ? <strong key={index}>{part.slice(2, -2)}</strong>
        : part.startsWith('`') && part.endsWith('`') && part.length > 2 ? <code key={index}>{part.slice(1, -1)}</code>
        : <Fragment key={index}>{part}</Fragment>)
  const blocks: ReactNode[] = []
  let list: string[] = []
  const flush = () => { if (list.length) { const items = list; blocks.push(<ul key={'l' + blocks.length}>{items.map((item, i) => <li key={i}>{inline(item)}</li>)}</ul>); list = [] } }
  text.split('\n').forEach((line, index) => {
    const bullet = /^\s*(?:[-*•]|\d+[.)])\s+(.*)$/.exec(line)
    if (bullet) { list.push(bullet[1] ?? ''); return }
    flush()
    if (line.trim() !== '') blocks.push(<p key={'p' + index}>{inline(line.replace(/^#+\s*/, ''))}</p>)
  })
  flush()
  return <>{blocks}</>
}

const STATE_LABEL: Record<ChatAction['status'], string> = { pending: 'Needs your OK', running: 'Running…', done: 'Done', failed: 'Failed', cancelled: 'Cancelled' }

function ActionCard({ action, busy, onDecide }: { action: ChatAction; busy: boolean; onDecide: (decision: 'confirm' | 'cancel', password?: string) => void }) {
  const pending = action.status === 'pending'
  const [password, setPassword] = useState('')
  const missing = action.needs_password === true && password.length < 8
  return (
    <div className={'ai-action ai-' + action.status} role="group" aria-label="Proposed change">
      <div className="ai-action-row">
        <span className="ai-state-dot" aria-hidden="true" />
        <span className="ai-summary">{action.summary}</span>
        <span className="ai-state">{STATE_LABEL[action.status]}</span>
      </div>
      <div className="ai-tech"><span className="ai-method">{action.method}</span><span className="ai-path">{action.path.replace(/^\/api\/v1\/organizations\/\d+/, '').replace(/^\/api\/v1/, '')}</span></div>
      {action.status === 'failed' && action.note && <p className="ai-note">{action.note}</p>}
      {pending && action.needs_password && (
        <label className="ai-secret">Password
          <input type="password" autoComplete="new-password" minLength={8} maxLength={72} placeholder="8+ characters" value={password} onChange={(event) => setPassword(event.target.value)} />
        </label>
      )}
      {pending && (
        <div className="ai-action-buttons">
          <button type="button" disabled={busy} onClick={() => onDecide('cancel')}><X size={13} />Cancel</button>
          <button type="button" className="ai-confirm" disabled={busy || missing} onClick={() => onDecide('confirm', action.needs_password ? password : undefined)}><Check size={13} />Confirm</button>
        </div>
      )}
    </div>
  )
}

/** Shows that the assistant is still working, with the seconds so a slow model does not look frozen. */
function Working() {
  const [seconds, setSeconds] = useState(0)
  useEffect(() => { const timer = window.setInterval(() => setSeconds((s) => s + 1), 1000); return () => window.clearInterval(timer) }, [])
  return (
    <div className="ai-row ai-assistant" aria-label="Assistant is working">
      <span className="ai-avatar"><Sparkles size={13} /></span>
      <span className="ai-working"><span className="ai-dots"><i /><i /><i /></span>{seconds < 4 ? 'Soch raha hoon…' : 'Kaam ho raha hai… ' + seconds + 's'}</span>
    </div>
  )
}

// The model may think and call several tools; the server stops a turn after about a minute.
const AI_TIMEOUT_MS = 100_000

export default function Assistant() {
  const { orgId, session, notify } = useWorkspace()
  const cache = useQueryClient()
  const base = '/api/v1/organizations/' + orgId + '/chat'
  const [activeId, setActiveId] = useState<number | null>(null)
  const [text, setText] = useState('')
  const [pendingText, setPendingText] = useState<string | null>(null)
  const [notice, setNotice] = useState<string | null>(null)
  const bottom = useRef<HTMLDivElement>(null)
  const input = useRef<HTMLTextAreaElement>(null)
  // Grow the message box with its text, up to the CSS max height.
  useEffect(() => { const box = input.current; if (box) { box.style.height = 'auto'; box.style.height = box.scrollHeight + 'px' } }, [text])
  const listKey = ['chat', orgId, session?.id]

  const list = useQuery({ queryKey: listKey, queryFn: ({ signal }) => apiRequest<ConversationList>(base + '/conversations', { signal }) })
  const conversations = list.data?.data.conversations ?? []
  const currentId = activeId ?? conversations[0]?.id ?? null
  const conversation = useQuery({
    queryKey: ['chat', orgId, session?.id, currentId], enabled: currentId !== null,
    queryFn: ({ signal }) => apiRequest<Conversation>(base + '/conversations/' + currentId, { signal }),
  })
  const items: ChatItem[] = conversation.data?.data.items ?? []

  function accept(turn: Turn) {
    cache.setQueryData(['chat', orgId, session?.id, turn.id], { data: { id: turn.id, title: turn.title, items: turn.items } })
    void cache.invalidateQueries({ queryKey: listKey })
    setNotice(turn.notice)
  }
  const create = useMutation({
    mutationFn: () => apiRequest<Conversation>(base + '/conversations', { method: 'POST', body: JSON.stringify({}) }),
    onSuccess: ({ data }) => { setActiveId(data.id); setNotice(null); void cache.invalidateQueries({ queryKey: listKey }) },
  })
  const send = useMutation({
    mutationFn: async ({ id, content }: { id: number; content: string }) => (await apiRequest<Turn>(base + '/conversations/' + id + '/messages', { method: 'POST', body: JSON.stringify({ content }) }, AI_TIMEOUT_MS)).data,
    onSuccess: accept,
    onError: (error) => setNotice(error instanceof Error ? error.message : 'The message could not be sent.'),
    onSettled: () => setPendingText(null),
  })
  const decide = useMutation({
    mutationFn: async ({ id, decision, password }: { id: string; decision: 'confirm' | 'cancel'; password?: string }) => (await apiRequest<Turn>(base + '/actions/' + id + '/' + decision, { method: 'POST', ...(password ? { body: JSON.stringify({ password }) } : {}) }, AI_TIMEOUT_MS)).data,
    onSuccess: accept,
    onError: (error) => { setNotice(error instanceof Error ? error.message : 'The decision could not be saved.'); void cache.invalidateQueries({ queryKey: ['chat', orgId, session?.id, currentId] }) },
  })
  const remove = useMutation({
    mutationFn: (id: number) => apiRequest(base + '/conversations/' + id, { method: 'DELETE' }),
    onSuccess: () => { setActiveId(null); notify('Chat deleted'); void cache.invalidateQueries({ queryKey: ['chat', orgId, session?.id] }) },
  })

  const busy = send.isPending || decide.isPending
  const shown = useMemo<ChatItem[]>(() => pendingText === null ? items
    : [...items, { type: 'message', id: -1, role: 'user', content: pendingText, at: '' }], [items, pendingText])
  useEffect(() => { bottom.current?.scrollIntoView({ block: 'end' }) }, [shown.length, busy])

  async function submit(event?: FormEvent, override?: string) {
    event?.preventDefault()
    const content = (override ?? text).trim()
    if (!content || busy) return
    let id = currentId
    if (id === null) id = (await create.mutateAsync()).data.id
    setText(''); setNotice(null); setPendingText(content)
    send.mutate({ id, content })
  }
  function onKey(event: KeyboardEvent<HTMLTextAreaElement>) {
    if (event.key === 'Enter' && !event.shiftKey) { event.preventDefault(); void submit() }
  }

  if (!orgId) return <Skeleton label="Loading assistant" />
  if (list.isError) return <ErrorState message="The assistant could not be opened." retry={() => void list.refetch()} />
  const configured = list.data?.data.configured !== false

  return (
    <div className="ai-page" aria-label="AI Assistant">
      <aside className="ai-rail">
        <button type="button" className="ai-new" onClick={() => { setActiveId(null); create.mutate() }} disabled={create.isPending}><Plus size={14} />New chat</button>
        <p className="ai-rail-label">Chats</p>
        <ul aria-label="Conversations">
          {conversations.map((c) => (
            <li key={c.id} className={c.id === currentId ? 'on' : ''}>
              <button type="button" title={c.title} onClick={() => { setActiveId(c.id); setNotice(null) }}>{c.title}</button>
              <button type="button" className="ai-del" aria-label={'Delete ' + c.title} onClick={() => remove.mutate(c.id)}><Trash2 size={12} /></button>
            </li>
          ))}
          {conversations.length === 0 && <li className="ai-empty-list">No chats yet</li>}
        </ul>
      </aside>
      <section className="ai-main">
        <header className="ai-head">
          <span className="ai-logo"><Sparkles size={14} /></span>
          <h1>{conversations.find((c) => c.id === currentId)?.title ?? 'AI Assistant'}</h1>
          <span className={'ai-status' + (configured ? '' : ' off')}><i />{configured ? 'Ready' : 'Not set up'}</span>
        </header>
        {!configured && <p className="ai-banner" role="alert">The AI key is not set up on the server yet. Ask your administrator to add it, then reload.</p>}
        <div className="ai-thread" role="log" aria-live="polite">
          <div className="ai-column">
            {shown.length === 0 && !conversation.isFetching && (
              <div className="ai-welcome">
                <span className="ai-logo"><Sparkles size={20} /></span>
                <h2>Aaj kya karna hai?</h2>
                <p>Campaigns, users, leads, reports. English ya Roman Urdu mein likhein. Har badlav se pehle aap Confirm karenge.</p>
                <div className="ai-chips">{SUGGESTIONS.map((s) => <button key={s} type="button" disabled={!configured || busy} onClick={() => void submit(undefined, s)}>{s}</button>)}</div>
              </div>
            )}
            {shown.map((item) => item.type === 'message'
              ? (
                <div key={item.type + item.id} className={'ai-row ai-' + item.role}>
                  {item.role === 'assistant' && <span className="ai-avatar"><Sparkles size={13} /></span>}
                  <div className="ai-msg"><Rich text={item.content} /></div>
                </div>
              )
              : <ActionCard key={item.id} action={item} busy={busy} onDecide={(decision, password) => decide.mutate({ id: item.id, decision, password })} />)}
            {busy && <Working />}
            {notice && <p className="ai-error" role="alert">{notice}</p>}
            <div ref={bottom} />
          </div>
        </div>
        <form className="ai-composer" onSubmit={(event) => void submit(event)}>
          <div className="ai-box">
            <textarea ref={input} aria-label="Message" rows={1} maxLength={2000} placeholder="Message likhein…" value={text}
              onChange={(event) => setText(event.target.value)} onKeyDown={onKey} disabled={!configured} />
            <button type="submit" aria-label="Send" disabled={!configured || busy || !text.trim()}><ArrowUp size={16} /></button>
          </div>
          <p className="ai-hint">Enter bhejta hai, Shift+Enter nayi line. Badlav sirf Confirm ke baad hote hain.</p>
        </form>
      </section>
    </div>
  )
}
