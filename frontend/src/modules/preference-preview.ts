export type PreviewKind='list'|'queue'|'did'
export const numberRouteLabels={
  extension:'Extension',ivr:'IVR menu',queue:'Queue',voicemail:'Voicemail box',conference:'Conference','time-condition':'Time condition',
  webhook:'Programmable voice (webhook)',
}
export type NumberRouteKind=keyof typeof numberRouteLabels
export const numberFilterLabels={
  anonymous:'Anonymous caller',dnc:'Internal DNC','area-code':'Area code',state:'State','caller-prefix':'Caller ID prefix',
}
export type NumberRule={field:keyof typeof numberFilterLabels;decision:'Block'|'Allow';enabled:boolean;value?:string}
export type NumberHeader={header:string;kind:'custom'|'lead';field:string}
export type Preferences=Record<string,string|number|boolean|number[]|NumberRule[]|NumberHeader[]>
export interface PreviewInput {
  instant:string; digit:string; elapsed:number; anonymous:boolean; blocked:boolean; consent:boolean;
  dnc?:boolean; areaCode?:string; state?:string; callerId?:string; destinationLabel?:string; destinationUnavailable?:boolean;
  headerName?:string; headerValue?:string; hasCaptureValue?:boolean
}

function matchesNumberRule(rule:NumberRule,input:PreviewInput){
  if(rule.field==='anonymous')return input.anonymous
  if(rule.field==='dnc')return !!input.dnc
  const value=input[rule.field==='area-code'?'areaCode':rule.field==='state'?'state':'callerId']
  if(!rule.value||!value)return false
  if(rule.field==='caller-prefix')return value.replace(/^\+/,'').startsWith(rule.value.replace(/^\+/,''))
  return rule.value.split(',').some(item=>item.trim().toUpperCase()===value.trim().toUpperCase())
}

export function previewPreferences(kind:PreviewKind,p:Preferences,input:PreviewInput):string{
  if(kind==='list'){
    if(p.active===false)return 'List is disabled.'
    if(!p.opens&&!p.closes)return 'No list-specific calling window is configured.'
    if(!p.opens||!p.closes||p.opens===p.closes||!p.timezone)return 'Set a time zone and two distinct window times.'
    let current:string
    try {
      current=new Intl.DateTimeFormat('en-GB',{timeZone:String(p.timezone),hourCycle:'h23',hour:'2-digit',minute:'2-digit'}).format(new Date(input.instant))
    }catch{return 'Enter a valid time and time zone.'}
    const opens=String(p.opens),closes=String(p.closes)
    const inside=opens<closes ? current>=opens&&current<closes : current>=opens||current<closes
    return current+' in '+p.timezone+' · '+(inside?'Inside':'Outside')+' the list calling window.'
  }
  if(kind==='queue'){
    if(p.press_one&&input.digit!=='1'){
      if(input.elapsed<Number(p.gate_seconds??10))return 'Waiting for the caller to press 1.'
      if(p.gate_failure!=='Continue to queue')return 'Gate timed out. End the preview.'
    }
    if(p.max_wait_seconds&&input.elapsed>=Number(p.max_wait_seconds))return 'Queue wait limit reached.'
    const agents=Array.isArray(p.agent_ids)?p.agent_ids.length:0
    return agents?'Queue accepted · '+agents+' assigned · '+String(p.strategy??'Default distribution'):'Queue accepted · No staff assigned.'
  }
  if(p.active===false)return 'Number is inactive. No destination is selected.'
  if(input.blocked&&p.screen_blocklist)return 'Stopped by blacklist screening.'
  if(input.anonymous&&p.screen_anonymous)return 'Stopped by anonymous caller screening.'
  const rules=p.screening_rules as NumberRule[]|undefined
  const match=rules?.find(rule=>rule.enabled&&matchesNumberRule(rule,input))
  if(match?.decision==='Block')return 'Stopped by inbound filter · '+numberFilterLabels[match.field]+'.'
  const route=p.route_type as NumberRouteKind|undefined
  if(!route&&!p.queue_id)return 'No destination configured.'
  if(route==='webhook')return p.voice_url?'Fetch call instructions from '+String(p.voice_url)+' · '+String(p.voice_method??'POST')+' · Recording off.':'Enter the voice URL for this route.'
  if(route&&!p.route_id)return 'Choose a destination for this route.'
  if(input.destinationUnavailable)return 'The saved destination is unavailable for this preview.'
  const target=input.destinationLabel??(route ? numberRouteLabels[route]+' #'+p.route_id : 'queue #'+p.queue_id)
  const matchingHeaders=(p.capture_headers as NumberHeader[]|undefined)?.filter(mapping=>
    input.headerValue&&mapping.header.toLowerCase()===input.headerName?.trim().toLowerCase())??[]
  const capture=matchingHeaders.length
    ? input.hasCaptureValue&&p.replace_captured_values!==true?' · Existing capture values kept.'
      :' · Capture preview for '+matchingHeaders.map(mapping=>mapping.kind+' field '+mapping.field).join(', ')+'.'
    : ''
  return 'Route to '+target+' · '+(p.recording==='After consent'&&input.consent?'Recording permitted by the simulated consent setting.':'Recording off.')+capture
}
