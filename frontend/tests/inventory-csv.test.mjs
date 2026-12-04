import assert from 'node:assert/strict'
import test from 'node:test'
import {inventoryCsv} from '../src/modules/inventory-csv.ts'
test('directory CSV quotes commas, quotes and lines, and neutralizes spreadsheet formulas',()=>{
  assert.equal(inventoryCsv([['x,y','a"b','line\nbreak',' =1+1',null,3]]),'"x,y","a""b","line\nbreak","\' =1+1","","3"\r\n')
})
