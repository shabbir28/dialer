import { useState } from 'react'
import { Button, Field, Modal } from '../../ui'

function scalarAt(root: unknown, path: string) {
  let current = root
  for (const key of path.split('.')) {
    if (!current || typeof current !== 'object' || !Object.hasOwn(current,key)) return undefined
    current=(current as Record<string,unknown>)[key]
  }
  return typeof current === 'string' || typeof current === 'number' ? String(current) : undefined
}

export function CidResponsePreview({fields,close}:{fields:Record<string,string|number>;close:()=>void}) {
  const [sample,setSample]=useState('{"caller":{"number":"2025550101","name":"Service desk"}}')
  const [result,setResult]=useState('')
  return <Modal title="Test caller ID mapping" onClose={close}>
    <p>Paste a synthetic JSON response. This preview runs in your browser.</p>
    <Field label="Response JSON"><textarea rows={6} value={sample} maxLength={16384} onChange={e=>{setSample(e.target.value);setResult('')}} /></Field>
    <Button onClick={()=>{
      try {
        const data:unknown=JSON.parse(sample)
        const number=scalarAt(data,String(fields.number_path))
        const name=fields.name_path ? scalarAt(data,String(fields.name_path)) : undefined
        setResult(!number ? 'Number path has no scalar value.' : [String(fields.prefix ?? '')+number,name].filter(Boolean).join(' · '))
      } catch {setResult('Enter valid JSON.')}
    }}>Test mapping</Button>
    {result && <p role="status">{result}</p>}
  </Modal>
}
