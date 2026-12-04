import { useEffect, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { BookOpen, Copy, ExternalLink, Search } from 'lucide-react'
import { Link, useSearchParams } from 'react-router-dom'
import { Button, EmptyState, ErrorState, Skeleton, ThemeButton } from './ui'

type Value = Record<string, unknown>
type Parameter = {$ref?:string; name:string; in:string; required?:boolean; description?:string; schema?:Value}
type Media = {schema?:Value; example?:unknown}
type ResponseDoc = {$ref?:string; description?:string; content?:Record<string,Media>}
type Operation = {
  operationId?:string; summary?:string; description?:string; tags?:string[]
  parameters?:Parameter[]; security?:Record<string,string[]>[]
  'x-key-permission'?:string
  requestBody?:{content?:Record<string,Media>}; responses:Record<string,ResponseDoc>
}
type ApiDocument = {
  openapi:string; info:{title:string;version:string}
  paths:Record<string, {parameters?:Parameter[]} & Partial<Record<Method,Operation>>>
  components:Record<string,Record<string,unknown>>
}
const methods = ['get','post','put','patch','delete'] as const
type Method = typeof methods[number]
type Entry = {id:string; method:Method; path:string; group:string; operation:Operation; parameters:Parameter[]}
const specPath = '/api/v1/openapi.json'

function resolve<T extends {$ref?:string}>(document:ApiDocument, value:T): T {
  const parts = value.$ref?.split('/')
  if (parts?.length !== 4 || parts[0] !== '#' || parts[1] !== 'components') return value
  return (document.components[parts[2]!]?.[parts[3]!] as T | undefined) ?? value
}

function operationList(document:ApiDocument):Entry[] {
  return Object.entries(document.paths).flatMap(([path,item])=>methods.flatMap(method=>{
    const operation=item[method]
    if(!operation)return []
    return [{id:operation.operationId??method+'-'+path, method,path,group:operation.tags?.[0]??'Other',
      operation,parameters:[...new Map([...(item.parameters??[]),...(operation.parameters??[])]
        .map(parameter=>resolve(document,parameter)).map(parameter=>[parameter.in+':'+parameter.name,parameter])).values()]}]
  }))
}

function authentication(operation:Operation) {
  if (operation.security?.some(requirement=>requirement.TenantClientToken || requirement.ClientKeyHeader)) return 'API key'
  if (operation.security?.some(requirement=>requirement.WorkspaceSession)) return 'Browser session'
  return 'Public'
}

function examples(entry:Entry, auth:string) {
  const { path,method,operation } = entry
  const url=window.location.origin+path
  const body=operation.requestBody?.content?.['application/json']
  const sample=body?.example===undefined?undefined:JSON.stringify(body.example,null,2)
  const unsafe=method!=='get'
  const curl = [
    'curl --globoff --request '+method.toUpperCase(),
    "  '"+url+"'",
    "  -H 'Accept: application/json'",
    ...(auth==='API key'?["  -H 'Authorization: Bearer YOUR_API_KEY'"]:[]),
    ...(auth==='Browser session'?["  --cookie cookies.txt",...(unsafe?["  -H 'X-XSRF-TOKEN: YOUR_SESSION_CSRF_TOKEN'"]:[])]:[]),
    ...(body ? ["  -H 'Content-Type: application/json'",
      sample ? "  --data '"+sample.replaceAll("'", "'\\''")+"'" : '  --data @request.json'] : []),
  ].join(' \\\n')
  const javascript=[
    ...(auth==='API key'?['const apiKey = process.env.DIALER_API_KEY']:[]),
    'const response = await fetch('+JSON.stringify(auth==='API key'?url:path)+', {',
    '  method: '+JSON.stringify(method.toUpperCase())+',',
    ...(auth==='Browser session'?["  credentials: 'same-origin',"]:[]),
    '  headers: {',
    "    Accept: 'application/json',",
    ...(auth==='API key'?["    Authorization: `Bearer ${apiKey}`,"]:[]),
    ...(auth==='Browser session'&&unsafe?["    'X-XSRF-TOKEN': csrfToken,"]:[]),
    ...(body?["    'Content-Type': 'application/json',"]:[]),
    '  },',
    ...(body?['  body: JSON.stringify('+(sample?.replaceAll('\n','\n  ')??'payload')+'),']:[]),
    '})',
    'const result = await response.json()',
  ].join('\n')
  return {curl,javascript}
}

export default function ApiReference() {
  const [params,setParams] = useSearchParams()
  const [search,setSearch] = useState('')
  const [authFilter,setAuthFilter] = useState('All')
  const [language,setLanguage] = useState<'curl'|'javascript'>('curl')
  const [copied,setCopied] = useState('')
  useEffect(()=>{
    window.document.title='API Reference · Custom Dialer'
    window.document.documentElement.dataset.theme=localStorage.getItem('dialer.theme')==='light'?'light':'dark'
  },[])
  const specification=useQuery({
    queryKey:['public-openapi'], queryFn:async ({signal})=>{
      const result=await fetch(specPath,{credentials:'omit',signal})
      if(!result.ok)throw new Error('The API specification could not be loaded.')
      const document:ApiDocument=await result.json()
      if(!document.openapi?.startsWith('3.')||!document.paths||!document.info||!document.components) {
        throw new Error('The API specification is invalid.')
      }
      return document
    },
  })
  const document=specification.data
  const operations=document?operationList(document):[]
  const filtered=operations.filter(entry=>(authFilter==='All'||authentication(entry.operation)===authFilter)&&
    search.toLowerCase().trim().split(/\s+/).every(term=>[
      entry.method,entry.path,entry.operation.summary,entry.operation['x-key-permission'],entry.group,
    ].join(' ').toLowerCase().includes(term)))
  const selected=filtered.find(entry=>entry.id===params.get('operation'))
    ?? (!search && authFilter==='All' ? filtered.find(entry=>entry.id==='keyGetCalls') : undefined) ?? filtered[0]
  const auth=selected?authentication(selected.operation):''
  const samples=selected?examples(selected,auth):null
  const groups=new Map<string,Entry[]>()
  for(const entry of filtered) groups.set(entry.group,[...(groups.get(entry.group)??[]),entry])
  return <div className="mx-auto max-w-7xl px-4 pb-10 sm:px-6">
    <header className="flex flex-wrap items-center justify-between gap-3 border-b border-[var(--line)] py-3">
      <Link className="flex items-center gap-2 font-semibold" to="/"><BookOpen size={18} aria-hidden="true"/> Custom Dialer</Link>
      <div className="flex flex-wrap items-center gap-2">
        <a className="btn btn-secondary" href={specPath}>OpenAPI JSON <ExternalLink size={14} aria-hidden="true"/></a>
        <ThemeButton/>
      </div>
    </header>
    <main>
      <section className="py-5">
        <h1 className="text-2xl font-semibold">API Reference</h1>
        <p className="text-muted mt-1">Use the versioned HTTP API for call observations, administrative workflows and simulations.</p>
        <details className="mt-3 rounded-md border border-[var(--line)] p-3">
          <summary className="cursor-pointer font-medium">Getting started and authentication</summary>
          <ol className="mt-3 list-decimal space-y-2 ps-5">
            <li>Open Access → API Keys to create a key with the permissions your integration needs.</li>
            <li>Keep the key in your integration server. Send it in <code>Authorization: Bearer</code> or <code>X-API-Key</code>. It selects the organization.</li>
            <li>Use the operation’s documented parameters and keep <code>X-Request-ID</code> from error responses for troubleshooting.</li>
          </ol>
          <p className="text-muted mt-3">Browser-session operations use Sanctum cookies. Writes and protected previews require the session’s XSRF token.</p>
        </details>
      </section>
      {specification.isPending?<Skeleton label="Loading API specification"/>:specification.isError?
        <ErrorState message={specification.error.message} retry={()=>void specification.refetch()}/>:
        <div className="grid min-w-0 grid-cols-1 items-start gap-4 lg:grid-cols-[minmax(235px,300px)_minmax(0,1fr)]">
          <nav aria-label="API operations" className="panel grid min-w-0 gap-3 p-3">
            <label className="search-input w-full"><Search size={15} aria-hidden="true"/><input type="search" value={search}
              aria-label="Search API operations" placeholder="Search operations" onChange={event=>setSearch(event.target.value)}/></label>
            <label className="field">Authentication<select value={authFilter} onChange={event=>setAuthFilter(event.target.value)}>
              {['All','API key','Browser session','Public'].map(option=><option key={option}>{option}</option>)}
            </select></label>
            <small className="text-muted" aria-live="polite">{filtered.length} {filtered.length===1?'operation':'operations'}</small>
            <div className="max-h-64 overflow-y-auto lg:max-h-[70vh]">
              {Array.from(groups,([group,entries])=><section key={group} className="mb-3">
                <h2 className="mb-1 text-sm font-semibold">{group}</h2>
                {entries.map(entry=><Link key={entry.id} to={'?operation='+encodeURIComponent(entry.id)}
                  onClick={()=>setCopied('')} aria-current={selected?.id===entry.id?'page':undefined}
                  className={'flex gap-2 rounded px-2 py-2 text-sm hover:bg-[var(--subtle)] '+(selected?.id===entry.id?'bg-[var(--subtle)]':'')}>
                  <code className="w-12 shrink-0">{entry.method.toUpperCase()}</code>
                  <span>{entry.operation.summary??entry.path}</span>
                </Link>)}
              </section>)}
            </div>
          </nav>
          {selected&&samples&&document?<article className="panel grid min-w-0 grid-cols-1 gap-4 p-4">
            <div><h2 className="text-xl font-semibold">{selected.operation.summary??selected.path}</h2>
              <p className="break-all text-sm"><code>{selected.method.toUpperCase()} {selected.path}</code></p>
              <p className="text-muted">{auth}{selected.operation['x-key-permission']?' · '+selected.operation['x-key-permission']:''}</p>
              {selected.operation.description&&<p className="mt-2">{selected.operation.description}</p>}
            </div>
            <section>
              <div className="mb-2 flex flex-wrap items-center justify-between gap-2">
                <h3 className="font-semibold">Request example</h3>
                <div className="flex flex-wrap gap-1">
                  <Button aria-pressed={language==='curl'} onClick={()=>{setLanguage('curl');setCopied('')}}>cURL</Button>
                  <Button aria-pressed={language==='javascript'} onClick={()=>{setLanguage('javascript');setCopied('')}}>JavaScript</Button>
                  <Button onClick={async ()=>{
                    try {await navigator.clipboard.writeText(samples[language]);setCopied('Copied')} catch {setCopied('Copy unavailable')}
                  }}><Copy size={14} aria-hidden="true"/> Copy</Button>
                </div>
              </div>
              {copied&&<small role="status">{copied}</small>}
              <Code>{samples[language]}</Code>
            </section>
            {selected.parameters.length>0&&<section><h3 className="mb-2 font-semibold">Parameters</h3><dl className="grid gap-2">
              {selected.parameters.filter(parameter=>parameter.name).map(parameter=><div className="border-t border-[var(--line)] py-2" key={parameter.in+parameter.name}>
                <dt><code>{parameter.name}</code> · {parameter.in}{parameter.required?' · Required':''}</dt>
                {parameter.description&&<dd className="text-muted">{parameter.description}</dd>}
              </div>)}
            </dl></section>}
            {selected.operation.requestBody?.content?.['application/json']?.schema&&<details>
              <summary className="cursor-pointer font-semibold">Request body schema</summary>
              <Code>{JSON.stringify(selected.operation.requestBody.content['application/json'].schema,null,2)}</Code>
            </details>}
            <section><h3 className="mb-2 font-semibold">Responses</h3>
              {Object.entries(selected.operation.responses).map(([status,value])=>{
                const response=resolve(document,value)
                const media=response.content?.['application/json']
                return <details key={status} className="border-t border-[var(--line)] py-2">
                  <summary className="cursor-pointer"><code>{status}</code> {response.description??''}</summary>
                  {(media?.example??media?.schema) !== undefined&&<Code>{JSON.stringify(media?.example??media?.schema,null,2)}</Code>}
                </details>
              })}
            </section>
          </article>:<EmptyState title="No matching operations">Try another path, method or permission.</EmptyState>}
        </div>}
    </main>
  </div>
}

function Code({children}:{children:string}) {
  return <pre className="max-w-full whitespace-pre-wrap [overflow-wrap:anywhere] rounded-md border border-[var(--line)] bg-[var(--subtle)] p-3 text-xs">
    <code>{children}</code>
  </pre>
}
