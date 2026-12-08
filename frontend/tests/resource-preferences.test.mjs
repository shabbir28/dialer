import assert from 'node:assert/strict'
import test from 'node:test'
import {previewPreferences} from '../src/modules/preference-preview.ts'
const input={instant:'2026-12-04T18:00:00Z',digit:'',elapsed:0,anonymous:false,blocked:false,consent:false}
test('calling windows include opening time and exclude closing time across midnight',()=>{
  const p={opens:'23:00',closes:'04:00',timezone:'Asia/Karachi'}
  assert.match(previewPreferences('list',p,input),/Inside/)
  assert.match(previewPreferences('list',p,{...input,instant:'2026-12-04T23:00:00Z'}),/Outside/)
})
test('queue rehearsal distinguishes gate wait, timeout and admitted staff',()=>{
  const p={press_one:true,gate_seconds:8,agent_ids:[2],max_wait_seconds:30}
  assert.match(previewPreferences('queue',p,input),/Waiting/)
  assert.match(previewPreferences('queue',p,{...input,elapsed:8}),/timed out/)
  assert.match(previewPreferences('queue',p,{...input,digit:'1'}),/1 assigned/)
  assert.match(previewPreferences('queue',p,{...input,digit:'1',elapsed:30}),/limit reached/)
})
test('DID rehearsal applies screening before routing and gates recording on consent',()=>{
  const p={screen_anonymous:true,screen_blocklist:true,queue_id:5,recording:'After consent'}
  assert.match(previewPreferences('did',p,{...input,anonymous:true}),/Stopped/)
  assert.match(previewPreferences('did',p,{...input,blocked:true}),/blacklist/)
  assert.match(previewPreferences('did',p,input),/Recording off/)
  assert.match(previewPreferences('did',p,{...input,consent:true}),/Recording permitted/)
})
test('ordered DID screening and header capture respect explicit inactive and blacklist checks',()=>{
  const p={
    route_type:'ivr',route_id:3,screen_blocklist:true,
    screening_rules:[
      {field:'caller-prefix',value:'120255501',decision:'Allow',enabled:true},
      {field:'area-code',value:'202, 212',decision:'Block',enabled:true},
    ],
    capture_headers:[{header:'X-Source',kind:'custom',field:'source_code'}],
  }
  const sample={...input,areaCode:'202',callerId:'+12025550100',headerName:'x-source',headerValue:'fixture'}
  assert.match(previewPreferences('did',p,sample),/Route to IVR menu #3.*custom field source_code/)
  assert.match(previewPreferences('did',p,{...sample,hasCaptureValue:true}),/Existing capture values kept/)
  assert.match(previewPreferences('did',{...p,replace_captured_values:true},{...sample,hasCaptureValue:true}),/custom field source_code/)
  assert.match(previewPreferences('did',p,{...sample,destinationUnavailable:true}),/destination is unavailable/)
  assert.match(previewPreferences('did',p,{...sample,callerId:'+12025550200'}),/Stopped by inbound filter/)
  assert.match(previewPreferences('did',p,{...sample,blocked:true}),/Stopped by blacklist/)
  assert.match(previewPreferences('did',{...p,active:false},sample),/Number is inactive/)
})
test('a programmable voice route needs a voice URL and then shows where the call instructions come from',()=>{
  const p={route_type:'webhook',voice_method:'POST'}
  assert.match(previewPreferences('did',p,input),/Enter the voice URL/)
  assert.match(previewPreferences('did',{...p,voice_url:'https://hooks.example.org/voice'},input),/Fetch call instructions from https:\/\/hooks.example.org\/voice · POST/)
  assert.match(previewPreferences('did',{...p,voice_url:'https://hooks.example.org/voice',active:false},input),/Number is inactive/)
})
