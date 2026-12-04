import {useState} from 'react'
import {Field} from '../ui'
import {previewPreferences,type Preferences,type PreviewKind,type PreviewInput} from './preference-preview'

export function PreferencePreview({kind,settings,destinationLabel,destinationUnavailable}:{
  kind:PreviewKind;settings:Preferences;destinationLabel?:string;destinationUnavailable?:boolean
}){
  const [sample,setSample]=useState<PreviewInput>(()=>({instant:new Date().toISOString(),digit:'',elapsed:0,anonymous:false,blocked:false,consent:false}))
  return <details><summary>Simulate these settings</summary><div className="grid gap-3 py-3">
    {kind==='list'?<Field label="Test instant (UTC)"><input type="datetime-local" value={sample.instant.slice(0,16)}
      onChange={e=>setSample({...sample,instant:e.target.value?e.target.value+':00Z':''})}/></Field>:
      kind==='queue'?<div className="editor-fields"><Field label="Caller input"><select value={sample.digit} onChange={e=>setSample({...sample,digit:e.target.value})}>
        <option value="">No input</option><option>1</option><option>2</option></select></Field>
        <Field label="Elapsed seconds"><input type="number" min={0} value={sample.elapsed} onChange={e=>setSample({...sample,elapsed:Math.max(0,Number(e.target.value))})}/></Field></div>:
        <div className="editor-fields">{([['anonymous','Anonymous caller'],['blocked','Blacklisted caller'],['dnc','Caller on internal DNC'],['consent','Recording consent present']] as const).map(([key,label])=>
          <label className="editor-switch" key={key}>{label}<input type="checkbox" role="switch" checked={sample[key]??false} onChange={e=>setSample({...sample,[key]:e.target.checked})}/></label>)}
          {([['areaCode','Test area code','202'],['state','Test state','CA'],['callerId','Test caller ID','+12025550100']] as const).map(([key,label,example])=>
            <Field key={key} label={label}><input value={sample[key]??''} placeholder={example} maxLength={16}
              onChange={e=>setSample({...sample,[key]:e.target.value})}/></Field>)}
          {Array.isArray(settings.capture_headers)&&settings.capture_headers.length>0&&<>
            <Field label="Sample header name"><input value={sample.headerName??''} placeholder="X-Source" maxLength={64}
              onChange={event=>setSample({...sample,headerName:event.target.value})}/></Field>
            <Field label="Sample header value"><input value={sample.headerValue??''} placeholder="example" maxLength={120}
              onChange={event=>setSample({...sample,headerValue:event.target.value})}/></Field>
            <label className="editor-switch">Lead already has a value<input type="checkbox" role="switch"
              checked={sample.hasCaptureValue??false} onChange={event=>setSample({...sample,hasCaptureValue:event.target.checked})}/></label>
          </>}
        </div>}
    <output aria-live="polite">{previewPreferences(kind,settings,{...sample,destinationLabel,destinationUnavailable})}</output>
  </div></details>
}
