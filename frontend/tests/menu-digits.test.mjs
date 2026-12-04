import assert from 'node:assert/strict'
import test from 'node:test'
import {menuGraph,readMenu} from '../src/modules/inbound/menu-digits.ts'

test('keypad digits share queue targets and round-trip a fallback without unreachable nodes',()=>{
  const plan={routes:{'0':'3','2':'3','9':'4'},fallback:'4'}
  const graph=menuGraph(plan)
  assert.deepEqual(readMenu(graph),plan)
  assert.deepEqual(graph.nodes.map(n=>n.type),['menu','queue','queue'])
  assert.equal(menuGraph({routes:{},fallback:''}).nodes.at(-1).type,'stop')
})

test('multi-level IVRs stay in the complete graph editor',()=>{
  assert.equal(readMenu({entry:'root',nodes:[
    {key:'root',type:'menu',choices:[{digit:'1',to:'sub'}],fallback:'end'},
    {key:'sub',type:'menu',choices:[],fallback:'end'},{key:'end',type:'stop'},
  ]}),null)
})
