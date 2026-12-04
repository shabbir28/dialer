import { useMutation } from '@tanstack/react-query'
import { useForm } from 'react-hook-form'
import { Button, DirtyFormGuard, ErrorState, Field, Modal } from '../../ui'

export interface InputField {
  name: string
  label: string
  type?: 'text'|'number'|'datetime-local'|'select'
  options?: {value:string;label:string}[]
  maxLength?:number
  max?:number
  min?:number
  initial?:string
}
export function ActionForm({title,fields,submit,close,complete,primary='Save'}:{
  title:string; fields:InputField[]; submit:(data:Record<string,string>)=>Promise<unknown>; close:()=>void; complete:()=>Promise<void>; primary?:string
}) {
  const {register,handleSubmit,formState}=useForm<Record<string,string>>({defaultValues:Object.fromEntries(fields.map(f=>[f.name,f.initial??'']))})
  const action=useMutation({mutationFn:async (data:Record<string,string>)=>{await submit(data)},onSuccess:complete})
  const discard=()=>{if(!action.isPending && (!formState.isDirty || window.confirm('Discard unsaved changes?')))close()}
  return <Modal title={title} onClose={discard}><form className="space-y-4" onSubmit={handleSubmit(data=>action.mutate(data))}>
    <DirtyFormGuard dirty={formState.isDirty && !action.isSuccess}/>
    {fields.map(f=><Field label={f.label} key={f.name}>{f.type==='select'?<select required {...register(f.name)}><option value="">Select…</option>{f.options?.map(o=><option key={o.value} value={o.value}>{o.label}</option>)}</select>:
    <input required type={f.type??'text'} min={f.min} max={f.max} maxLength={f.maxLength} {...register(f.name)}/>}</Field>)}
    {action.isError && <ErrorState message={action.error.message}/>}
    <div className="flex justify-end gap-2"><Button onClick={discard} disabled={action.isPending}>Cancel</Button><Button type="submit" variant="primary" disabled={action.isPending}>{primary}</Button></div>
  </form></Modal>
}
export const opt=(value:string|number,label?:string)=>({value:String(value),label:label??String(value)})
