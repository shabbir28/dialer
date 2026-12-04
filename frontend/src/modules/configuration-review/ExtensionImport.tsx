import { useState } from 'react'
import {apiRequest,ApiError} from '../../workspace-api'
import {Button,Field,Modal,ErrorState} from '../../ui'

export function ExtensionImport({base,close,saved}:{base:string;close:()=>void;saved:(message:string)=>Promise<void>}){
  const [csv,setCsv]=useState('')
  const [review,setReview]=useState<{accepted:number;skipped:number}|null>(null)
  const [error,setError]=useState('')
  const [busy,setBusy]=useState(false)
  function update(value:string){setCsv(value);setReview(null);setError('')}
  async function run(apply:boolean){
    setBusy(true);setError('')
    try{
      const {data}=await apiRequest<{accepted:number;skipped:number}>(base+'/extensions/import',{method:'POST',body:JSON.stringify({csv,apply})})
      if(apply){await saved(data.accepted+' extension records added · '+data.skipped+' skipped');close()}
      else setReview(data)
    }catch(e){setError(e instanceof ApiError?e.fields.csv??e.message:'Could not process this CSV.');setReview(null)}
    finally{setBusy(false)}
  }
  return <Modal title="Import extensions" onClose={()=>{if(!busy)close()}}><div className="grid gap-3">
    <Field label="CSV file"><input type="file" accept=".csv,text/csv" disabled={busy} onChange={async e=>{
      const file=e.target.files?.[0];if(!file)return
      if(file.size>65536){update('');setError('Choose a file up to 64 KiB.');return}
      setBusy(true);try{update(await file.text())}catch{update('');setError('Could not read that file.')}finally{setBusy(false)}
    }}/></Field>
    <Field label="CSV contents"><textarea rows={5} disabled={busy} value={csv} maxLength={65536} placeholder={'Code,Name\nDESK_101,Support desk'} onChange={e=>update(e.target.value)}/></Field>
    <p>Import up to 250 local inventory records. Existing codes and archived rows are skipped.</p>
    {review&&<p role="status">{review.accepted} to add · {review.skipped} skipped</p>}{error&&<ErrorState message={error}/>}
    <div className="flex justify-end gap-2"><Button disabled={busy} onClick={close}>Cancel</Button>
      <Button variant="primary" disabled={busy||!csv.trim()||review?.accepted===0} onClick={()=>void run(!!review)}>{review?'Apply import':'Preview import'}</Button></div>
  </div></Modal>
}
