import { Field } from '../../ui'

export type Dates={from:string;to:string}
export function inDates(timestamp:string|undefined,dates:Dates){
  if(!dates.from&&!dates.to)return true
  if(!timestamp)return false
  const time=new Date(timestamp)
  if(!Number.isFinite(time.valueOf()))return false
  const day=time.toISOString().slice(0,10)
  return (!dates.from||day>=dates.from)&&(!dates.to||day<=dates.to)
}
export function RecordedDates({dates,change}:{dates:Dates;change:(next:Dates)=>void}){
  return <div className="flex flex-wrap gap-3"><Field label="Recorded from (UTC)"><input type="date" value={dates.from} max={dates.to||undefined} onChange={e=>change({...dates,from:e.target.value})}/></Field>
    <Field label="Recorded through (UTC)"><input type="date" value={dates.to} min={dates.from||undefined} onChange={e=>change({...dates,to:e.target.value})}/></Field></div>
}
