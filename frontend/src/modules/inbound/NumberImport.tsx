import { useState } from 'react'
import { ApiError, apiRequest } from '../../workspace-api'
import { Button, ErrorState, Field, Modal, Status } from '../../ui'
import { Pagination, usePaged } from '../../Pagination'

type Preview = {accepted:number; skipped:number; rows:{number:string;description:string;status:'ready'|'duplicate'|'imported'}[]}

export function NumberImport({mode,base,close,saved}:{mode:'paste'|'file';base:string;close:()=>void;saved:(count:number)=>Promise<void>}) {
  const [csv,setCsv] = useState('')
  const [preview,setPreview] = useState<Preview|null>(null)
  const [busy,setBusy] = useState(false)
  const [error,setError] = useState('')
  const rows=usePaged(preview?.rows??[],10)
  function update(text:string) {rows.setPage(1);setCsv(text);setPreview(null);setError('')}
  async function send(apply:boolean) {
    setBusy(true)
    try {
      setError('')
      const result=await apiRequest<Preview>(base+'/destinations/number-import',{method:'POST',body:JSON.stringify({csv,apply})})
      if(apply)await saved(result.data.accepted)
      else setPreview(result.data)
    } catch(failure) {
      setPreview(null)
      setError(failure instanceof ApiError?failure.fields.csv??failure.message:'Could not load the import.')
    } finally {setBusy(false)}
  }
  return <Modal title={mode==='file'?'Import numbers':'Paste numbers'} onClose={()=>{if(!busy)close()}}>
    <div className="grid gap-3">
      <p>Review up to 250 numbers. Imported numbers start as drafts and require approval before they can be used.</p>
      {mode==='file'&&<Field label="CSV file"><input type="file" accept=".csv,text/csv" disabled={busy} onChange={async e=>{
        const file=e.target.files?.[0]
        if(!file)return
        if(file.size>32768){update('');setError('Choose a CSV under 32 KiB.');return}
        setBusy(true)
        try {update(await file.text())} catch {update('');setError('Could not read the CSV.')} finally {setBusy(false)}
      }}/></Field>}
      <Field label="Numbers and descriptions"><textarea value={csv} disabled={busy} rows={5} maxLength={32768}
        placeholder={'+12025550100,Support\n+12025550101'} onChange={e=>update(e.target.value)}/></Field>
      {preview&&<><p role="status">{preview.accepted} to add · {preview.skipped} skipped</p>
        <div className="table-scroll max-h-52" tabIndex={0} aria-label="Import preview"><table>
          <thead><tr><th>Number</th><th>Description</th><th>Result</th></tr></thead>
          <tbody>{rows.rows.map((row,index)=><tr key={row.number+':'+index}>
            <td>{row.number}</td><td>{row.description||'—'}</td><td><Status tone={row.status==='ready'?'good':'neutral'}>{row.status==='ready'?'Ready':'Duplicate'}</Status></td>
          </tr>)}</tbody>
        </table></div>
        <Pagination {...rows.pager} records="numbers"/></>}
      {error&&<ErrorState message={error}/>}
      <div className="flex justify-end gap-2"><Button disabled={busy} onClick={close}>Cancel</Button>
        <Button variant="primary" disabled={busy||!csv.trim()||preview?.accepted===0} onClick={()=>void send(!!preview)}>
          {preview?'Import drafts':'Review numbers'}
        </Button></div>
    </div>
  </Modal>
}
