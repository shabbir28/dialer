import { Fragment, useEffect, useMemo, useRef, useState, type FormEvent, type KeyboardEvent, type ReactNode } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Bot, Check, MessageSquarePlus, SendHorizontal, Sparkles, Trash2, X } from 'lucide-react'
import { apiRequest } from '../../workspace-api'
import { useWorkspace } from '../../workspace-context'
import { ErrorState, Skeleton } from '../../ui'
import type { ChatAction, ChatItem, Conversation, ConversationList, Turn } from './types'
import './chat.css'

const SUGGESTIONS = [
  'FE ki campaign bana do',
  'Meri saari campaigns dikhao',
  'Aaj ki calls ka summary batao',
  'Medicare campaign ka dial level 2 kar do',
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
    const bullet = /^\s*[-*•]\s+(.*)$/.exec(line)
    if (bullet) { list.push(bullet[1] ?? ''); return }
    flush()
    blocks.push(line.trim() === '' ? <br key={'b' + index} /> : <p key={'p' + index}>{inline(line)}</p>)
  })
  flush()
  return <>{blocks}</>
}

function ActionCard({ action, busy, onDecide }: { action: ChatAction; busy: boolean; onDecide: (decision: 'confirm' | 'cancel') => void }) {
  const pending = action.status === 'pending'
  return (
    <div className={'ai-action ai-' + action.status} role="group" aria-label="Proposed change">
      <div className="ai-action-head">
        <span className="ai-method">{action.method}</span>
        <span className="ai-path">{action.path.replace(/^\/api\/v1\/organizations\/\d+/, '')}</span>
        <span className="ai-state">{pending ? 'Needs your OK' : action.status === 'running' ? 'Running…' : action.status === 'done' ? 'Done' : action.status === 'failed' ? 'Failed' : 'Cancelled'}</span>
      </div>
      <p>{action.summary}</p>
      {action.status === 'failed' && action.note && <p className="ai-note">{action.note}</p>}
      {pending && (
        <div className="ai-action-buttons">
          <button type="button" className="ai-confirm" disabled={busy} onClick={() => onDecide('confirm')}><Check size={14} />Confirm</button>
          <button type="button" className="ai-cancel" disabled={busy} onClick={() => onDecide('cancel')}><X size={14} />Cancel</button>
        </div>
      )}
    </div>
  )
}

export default function Assistant() {
  const { orgId, session, notify } = useWorkspace()
  const cache = useQueryClient()
  const base = '/api/v1/organizations/' + orgId + '/chat'
  const [activeId, setActiveId] = useState<number | null>(null)
  const [text, setText] = useState('')
  const [pendingText, setPendingText] = useState<string | null>(null)
  const [notice, setNotice] = useState<string | null>(null)
  const bottom = useRef<HTMLDivElement>(null)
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
    mutationFn: async ({ id, content }: { id: number; content: string }) => (await apiRequest<Turn>(base + '/conversations/' + id + '/messages', { method: 'POST', body: JSON.stringify({ content }) })).data,
    onSuccess: accept,
    onError: (error) => setNotice(error instanceof Error ? error.message : 'The message could not be sent.'),
    onSettled: () => setPendingText(null),
  })
  const decide = useMutation({
    mutationFn: async ({ id, decision }: { id: string; decision: 'confirm' | 'cancel' }) => (await apiRequest<Turn>(base + '/actions/' + id + '/' + decision, { method: 'POST' })).data,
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
        <button type="button" className="ai-new" onClick={() => { setActiveId(null); create.mutate() }} disabled={create.isPending}><MessageSquarePlus size={15} />New chat</button>
        <ul aria-label="Conversations">
          {conversations.map((c) => (
            <li key={c.id} className={c.id === currentId ? 'on' : ''}>
              <button type="button" onClick={() => { setActiveId(c.id); setNotice(null) }}>{c.title}</button>
              <button type="button" className="ai-del" aria-label={'Delete ' + c.title} onClick={() => remove.mutate(c.id)}><Trash2 size={13} /></button>
            </li>
          ))}
          {conversations.length === 0 && <li className="ai-empty-list">No chats yet</li>}
        </ul>
      </aside>
      <section className="ai-main">
        <header className="ai-head"><Bot size={18} /><h1>AI Assistant</h1><span>Poocho ya bolo, main kar dunga. Har badlav se pehle aap ki Confirm.</span></header>
        {!configured && <p className="ai-banner" role="alert">The AI key is not set up on the server yet. Ask your administrator to add it, then reload.</p>}
        <div className="ai-thread" role="log" aria-live="polite">
          {shown.length === 0 && !conversation.isFetching && (
            <div className="ai-welcome">
              <Sparkles size={26} />
              <h2>Kya karna hai?</h2>
              <p>Campaigns, users, lists, reports, kuch bhi. Apni zaban mein likhein.</p>
              <div className="ai-chips">{SUGGESTIONS.map((s) => <button key={s} type="button" disabled={!configured || busy} onClick={() => void submit(undefined, s)}>{s}</button>)}</div>
            </div>
          )}
          {shown.map((item) => item.type === 'message'
            ? <div key={item.type + item.id} className={'ai-msg ai-' + item.role}><Rich text={item.content} /></div>
            : <ActionCard key={item.id} action={item} busy={busy} onDecide={(decision) => decide.mutate({ id: item.id, decision })} />)}
          {busy && <div className="ai-msg ai-assistant ai-typing" aria-label="Assistant is working"><i /><i /><i /></div>}
          {notice && <p className="ai-error" role="alert">{notice}</p>}
          <div ref={bottom} />
        </div>
        <form className="ai-composer" onSubmit={(event) => void submit(event)}>
          <textarea aria-label="Message" rows={1} maxLength={2000} placeholder="Yahan likhein… (Enter = bhejein, Shift+Enter = nayi line)" value={text}
            onChange={(event) => setText(event.target.value)} onKeyDown={onKey} disabled={!configured} />
          <button type="submit" aria-label="Send" disabled={!configured || busy || !text.trim()}><SendHorizontal size={17} /></button>
        </form>
      </section>
    </div>
  )
}
