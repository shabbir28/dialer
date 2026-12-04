export function inventoryCsv(rows: (string|number|boolean|null)[][]):string {
  return rows.map(row=>row.map(value=>{
    const raw=String(value??'')
    const safe=/^[\s]*[=+@-]|^[\t\r]/.test(raw) ? "'"+raw : raw
    return '"'+safe.replaceAll('"','""')+'"'
  }).join(',')).join('\r\n')+'\r\n'
}

export function downloadInventory(name:string,rows:(string|number|boolean|null)[][]) {
  const url=URL.createObjectURL(new Blob(['\uFEFF',inventoryCsv(rows)],{type:'text/csv;charset=utf-8'}))
  const link=document.createElement('a')
  link.href=url
  link.download=name
  link.click()
  window.setTimeout(()=>URL.revokeObjectURL(url),1000)
}
