import { todayChoice, windowUrl } from '../date-range'
import { useEffect, useId, useRef, useState, type ReactNode } from 'react'
import { Controller, useForm } from 'react-hook-form'
import { useQuery } from '@tanstack/react-query'
import { z } from 'zod'
import { DataTable, type Column } from '../DataTable'
import { Button, ErrorState, Modal, Tabs, PageHeader } from '../ui'
import { ApiError, apiRequest } from '../workspace-api'

export type FormValues = Record<string, string>
export interface InputField {
  name: string
  label: string
  type?: 'text' | 'date' | 'datetime-local' | 'number' | 'multiline' | 'csv' | 'email' | 'tel' | 'url' | 'password'
  inputMode?: 'numeric'
  options?: (string | { value: string; label: string })[]
  initial?: string
  help?: string
  placeholder?: string
  optional?: boolean
  switch?: boolean
  readOnly?: boolean
  visibleWhen?: { field: string; equals: string }
  show?: (values: FormValues) => boolean
  /** Fills this field from another one while the person has not typed in it themselves. */
  autoFill?: { from: string; make: (source: string) => string }
  render?: (control: { id: string; value: string; setValue: (value: string) => void }) => ReactNode
}

export function ActionForm({
  title,
  fields,
  schema,
  onSave,
  onClose,
  submitLabel = 'Save',
  sections,
  editor = false,
  grouped = false,
  panelGroups,
  description,
}: {
  title: string
  fields: InputField[]
  schema: z.ZodType
  onSave(values: FormValues): Promise<void>
  onClose(): void
  submitLabel?: string
  sections?: Record<string, string[]>
  editor?: boolean
  grouped?: boolean
  panelGroups?: Record<string, Record<string, string[]>>
  description?: string
}) {
  const id = useId()
  const { register, control, handleSubmit, setError, setValue, getValues, watch, formState } = useForm<FormValues>({
    defaultValues: Object.fromEntries(
      fields.map((field) => {
        const first = field.options?.[0]
        return [field.name, field.initial ?? (typeof first === 'string' ? first : first?.value) ?? '']
      }),
    ),
  })
  const [failure, setFailure] = useState('')
  const autoFields = fields.filter(field => field.autoFill)
  const autoSources = autoFields.map(field => watch(field.autoFill!.from)).join('\u0000')
  const autoLast = useRef<Record<string, string>>({})
  useEffect(() => {
    for (const field of autoFields) {
      // Keep following the source until the person types in this field themselves.
      const current = getValues(field.name) ?? ''
      if (current !== '' && current !== autoLast.current[field.name]) continue
      const made = field.autoFill!.make(getValues(field.autoFill!.from) ?? '')
      autoLast.current[field.name] = made
      setValue(field.name, made)
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [autoSources])
  const names = Object.keys(sections ?? {})
  const [fileError, setFileError] = useState('')
  const [section, setSection] = useState(names[0] ?? '')
  const groupOf = (key: string) => names.find(n => sections?.[n]?.includes(key)) ?? names[0] ?? ''
  function reveal(field: string) {
    setSection(groupOf(field))
    requestAnimationFrame(() => document.getElementById(id + field)?.focus())
  }
  useEffect(() => {
    if (!formState.isDirty) return
    const warn = (event: BeforeUnloadEvent) => {
      event.preventDefault()
      event.returnValue = ''
    }
    window.addEventListener('beforeunload', warn)
    return () => window.removeEventListener('beforeunload', warn)
  }, [formState.isDirty])

  function close() {
    if (!formState.isSubmitting && (!formState.isDirty || window.confirm('Discard unsaved changes?')))
      onClose()
  }
  const submit = handleSubmit(async (values) => {
    setFailure('')
    const parsed = schema.safeParse(values)
    if (!parsed.success) {
      for (const issue of parsed.error.issues) setError(String(issue.path[0]), { message: issue.message })
      reveal(String(parsed.error.issues[0]?.path[0]))
      return
    }
    try {
      await onSave(values)
      onClose()
    } catch (error) {
      if (error instanceof ApiError) {
        for (const [field, message] of Object.entries(error.fields)) setError(field, { message })
        const first = Object.keys(error.fields)[0]
        if (first) reveal(first)
      }
      setFailure(error instanceof Error ? error.message : 'Could not save changes.')
    }
  })
  useEffect(() => {
    if (!editor) return
    const escape = (event: KeyboardEvent) => {
      if (event.key === 'Escape' && !event.defaultPrevented) close()
    }
    window.addEventListener('keydown', escape)
    return () => window.removeEventListener('keydown', escape)
  })
  function renderField(field:InputField) {
          const message = formState.errors[field.name]?.message
          // Keep all controls registered so first-submit validation also sees unopened tabs.
          const hidden = (!!sections && !grouped && groupOf(field.name) !== section)
            || !!(field.visibleWhen && watch(field.visibleWhen.field) !== field.visibleWhen.equals)
            || (field.show ? !field.show(watch()) : false)
          if (field.switch) return <div key={field.name} hidden={hidden} className="editor-switch">
            <label htmlFor={id + field.name}>{field.label}</label>
            <Controller name={field.name} control={control} render={({field: binding}) =>
              <input type="checkbox" role="switch" id={id + field.name} ref={binding.ref} checked={binding.value === 'Yes'}
                onBlur={binding.onBlur} onChange={e => binding.onChange(e.target.checked ? 'Yes' : 'No')} />} />
          </div>
          if (field.render) return <div key={field.name} hidden={hidden} className="editor-wide">
            <Controller name={field.name} control={control} render={({field: binding}) => <>
              {field.render!({id: id + field.name, value: binding.value, setValue: binding.onChange})}
              {message && <small role="alert">{message}</small>}
            </>} />
          </div>
          const props = {
            ...register(field.name),
            id: id + field.name,
            required: !field.optional,
            'aria-invalid': Boolean(message),
            'aria-describedby': id + field.name + '-info',
          }
          return (
            <div hidden={hidden} className={'grid gap-1' + (field.type === 'multiline' || field.type==='csv' ? ' editor-wide' : '')} key={field.name}>
              <label htmlFor={props.id}>
                {field.label}
                {!field.optional && <span aria-hidden="true"> *</span>}
              </label>
              {field.options ? (
                <select {...props} disabled={field.readOnly}>
                  {field.options.map((option) =>
                    typeof option === 'string' ? (
                      <option key={option}>{option}</option>
                    ) : (
                      <option key={option.value} value={option.value}>
                        {option.label}
                      </option>
                    ),
                  )}
                </select>
              ) : field.type === 'csv' ? (
                <>
                  <textarea {...props} rows={5} placeholder={'number,state,areacode,weight\n2025550100,DC,202,1'}/>
                  <div className="flex flex-wrap items-center gap-3">
                    <label className="field">Upload CSV<input type="file" accept=".csv,text/csv" onChange={async event=>{
                      const file=event.target.files?.[0]
                      if(!file)return
                      try{
                        if(file.size>32768)throw new Error('Choose a CSV under 32 KiB.')
                        setValue(field.name,await file.text(),{shouldDirty:true})
                        setFileError('')
                      }catch(error){setFileError(error instanceof Error?error.message:'Could not read the CSV.')}
                    }}/></label>
                    <a className="text-link" download="caller-id-template.csv" href={'data:text/csv;charset=utf-8,'+encodeURIComponent('number,state,areacode,weight,name,provider,linetype,dno\r\n2025550100,DC,202,1,Support,Fixture,voip,no\r\n')}>CSV template</a>
                  </div>
                  {watch(field.name)?.trim()&&<small>{Math.max(0,watch(field.name).trim().split(/\r?\n/).filter(line=>line.trim()).length-1)} data rows ready for validation</small>}
                  {fileError&&<span role="alert">{fileError}</span>}
                </>
              ) : field.type === 'multiline' ? (
                <textarea {...props} rows={4} placeholder={field.placeholder} />
              ) : (
                <input {...props} type={field.type ?? 'text'} placeholder={field.placeholder} readOnly={field.readOnly}
                  step={field.type==='number'?'any':undefined} inputMode={field.inputMode}
                  autoComplete={field.type==='password'?'new-password':undefined}/>
              )}
              <small id={props['aria-describedby']} role={message ? 'alert' : undefined}>
                {message ?? field.help}
              </small>
            </div>
          )
  }
  const panelLayout = grouped || !!panelGroups
  const form = <form id={id + '-form'} className={editor && !panelLayout ? 'editor-body panel grid gap-4 p-4' : 'grid gap-4'} onSubmit={submit} noValidate={!!sections}>
        {!grouped && names.length > 1 && <Tabs label={title + ' sections'} tabs={names.map(label => ({ id: label, label }))}
          value={section} onChange={setSection} />}
        {panelLayout && sections ? (
          grouped ? <div className="outbound-editor-groups">{names.map(name=><section key={name} className="panel outbound-editor-group">
            <h2>{name}</h2><div className="editor-fields">{fields.filter(field=>groupOf(field.name)===name).map(renderField)}</div>
          </section>)}</div> : names.map(name => {
            const panels = panelGroups?.[name] ?? { [name]: sections[name]! }
            return <div className="outbound-editor-groups" key={name} hidden={name!==section}>
              {Object.entries(panels).map(([heading, keys]) => <section key={heading} className="panel outbound-editor-group">
                <h2>{heading}</h2><div className="editor-fields">{keys.flatMap(key=>{
                  const field = fields.find(item=>item.name===key)
                  return field ? [renderField(field)] : []
                })}</div>
              </section>)}
            </div>
          })
        ) : <div className={editor ? 'editor-fields' : 'grid gap-4'}>{fields.map(renderField)}</div>}
        {failure && <ErrorState message={failure} />}
        {!editor && <div className="flex justify-end gap-2">
          <Button onClick={close} disabled={formState.isSubmitting}>
            Cancel
          </Button>
          <Button type="submit" variant="primary" disabled={formState.isSubmitting}>
            {formState.isSubmitting ? 'Saving…' : submitLabel}
          </Button>
        </div>}
      </form>
  if (editor) return <section className={'record-page page-stack'+(panelLayout?' outbound-editor':'')} aria-label="Record editor">
    <PageHeader title={title} description={description}>
      <Button onClick={close} disabled={formState.isSubmitting}>Cancel</Button>
      <Button type="submit" form={id + '-form'} variant="primary" disabled={formState.isSubmitting}>{formState.isSubmitting ? 'Saving…' : submitLabel}</Button>
    </PageHeader>{form}
  </section>
  return <Modal title={title} onClose={close}>{form}</Modal>
}

export function Register<T extends { id: number }>({
  title,
  url,
  columns,
  actions,
  empty,
  summary,
  dated = false,
}: {
  title: string
  url: string
  columns: Column<T>[]
  actions?: (row: T) => ReactNode
  empty: string
  summary?: (rows: T[], total: number) => ReactNode
  /** The endpoint accepts a from/to window; the register then starts on today. */
  dated?: boolean
}) {
  const [days, setDays] = useState(todayChoice)
  const [page, setPage] = useState(1)
  const [size, setSize] = useState(25)
  const listUrl = dated ? windowUrl(url, days) : url
  const result = useQuery<Awaited<ReturnType<typeof apiRequest<T[]>>>>({
    queryKey: ['register', url, page, size, listUrl],
    // Keep the current rows on screen while another page of the same register loads.
    placeholderData: (previous, query) => (query?.queryKey[1] === url ? previous : undefined),
    queryFn: ({ signal }) =>
      apiRequest<T[]>(listUrl + (listUrl.includes('?') ? '&' : '?') + 'per_page=' + size + '&page=' + page, {
        signal,
      }),
  })
  const total = result.data?.meta.total
  useEffect(() => {
    if (total !== undefined && page > Math.max(1, Math.ceil(total / size))) {
      setPage(Math.max(1, Math.ceil(total / size)))
    }
  }, [page, size, total])
  if (result.isPending)
    return (
      <div className="panel p-6" role="status" aria-busy="true">
        Loading {title.toLowerCase()}…
      </div>
    )
  if (result.isError) return <ErrorState message={result.error.message} retry={() => void result.refetch()} />
  return (
    <>
      {summary?.(result.data.data, total ?? result.data.data.length)}
      <DataTable
        key={url}
        title={title}
        columns={columns}
        rows={result.data.data}
        rowId={(row) => row.id}
        empty={empty}
        actions={actions}
        serverDate={dated ? { value: days, change: (next) => { setDays(next); setPage(1) } } : undefined}
        serverPage={{ page, size, total: total ?? result.data.data.length, change: setPage, busy: result.isPlaceholderData,
          resize: (next) => { setSize(next); setPage(1) } }}
      />
    </>
  )
}
