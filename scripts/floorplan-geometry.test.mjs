import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import ts from 'typescript';
const source=ts.transpileModule(fs.readFileSync('src/components/floorplan/geometry.ts','utf8'),{compilerOptions:{module:ts.ModuleKind.ESNext}}).outputText;
const g=await import('data:text/javascript;base64,'+Buffer.from(source).toString('base64'));
test('adjacent booth edges remain usable while real overlap is flagged on both booths',()=>{
 const a={booth_id:1,x:0,y:0,width:30,height:40},b={booth_id:2,x:30,y:0,width:40,height:30};
 assert.deepEqual([...g.conflictingBooths([a,b],[])],[]);
 assert.deepEqual([...g.conflictingBooths([a,{...b,x:29}],[])],[1,2]);
});
test('protected aisles block booths but may intersect each other',()=>{
 const booth={booth_id:4,x:40,y:40,width:60,height:60};
 assert.deepEqual([...g.conflictingBooths([booth],[{x:80,y:0,width:30,height:200,label:'Exit aisle'}])],[4]);
 assert.deepEqual([...g.conflictingBooths([],[{x:0,y:0,width:100,height:30,label:'A'},{x:0,y:0,width:30,height:100,label:'B'}])],[]);
});
test('dragging snaps in drawing coordinates and cannot move beyond the hall',()=>{
 assert.deepEqual(g.moveRect({x:0,y:0,width:120,height:60},949,599,10),{x:880,y:540,width:120,height:60});
 assert.deepEqual(g.moveRect({x:0,y:0,width:30,height:30},-20,34,10),{x:0,y:30,width:30,height:30});
 assert.deepEqual(g.drawingPoint({x:300,y:180},{x:100,y:20},2),{x:100,y:80});
});
test('rotation swaps drawing dimensions without altering real booth area or pricing',()=>{
 const r=g.rotateRect({x:900,y:500,width:100,height:40});
 assert.equal(r.width,40);assert.equal(r.height,100);assert(g.validRect(r));assert.equal(r.width*r.height,4000);
});
test('placement finds free space and refuses a fully blocked plan',()=>{
 const p=g.freePosition(30,30,[{booth_id:1,x:0,y:0,width:30,height:30}],[]);
 assert.deepEqual(p,{x:30,y:0,width:30,height:30});
 assert.equal(g.freePosition(30,30,[],[{x:0,y:0,width:1000,height:600,label:'Protected hall'}]),null);
});
test('numeric inspector rejects non-finite, fractional, undersized and outside geometry',()=>{
 for(const bad of [{x:0,y:0,width:9,height:30},{x:0,y:0,width:1001,height:30},{x:970,y:580,width:30,height:30},{x:0.1,y:0,width:30,height:30},{x:NaN,y:0,width:30,height:30}])assert.equal(g.validRect(bad),false);
 assert(g.validRect({x:970,y:570,width:30,height:30}));
});
