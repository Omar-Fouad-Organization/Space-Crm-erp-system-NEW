import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import ts from 'typescript';
const source=ts.transpileModule(fs.readFileSync('src/components/floorplan/geometry.ts','utf8'),{compilerOptions:{module:ts.ModuleKind.ESNext,target:ts.ScriptTarget.ES2022}}).outputText;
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

test('metric dimensions preserve one centimetre and reject excess decimal precision without rounding',()=>{
 assert.equal(g.metresToUnits('3.15'),315);assert.equal(g.metresToUnits('0.01'),1);assert.equal(g.metresToUnits('9999.99'),999999);
 assert.equal(g.metresToUnits('0',true),0);
 for(const value of ['3.001','1e2','-1','0','10000.00','NaN',''])assert.equal(g.metresToUnits(value),null,value);
 assert.equal(g.unitsToMetres(301),'3.01');
});

test('measured halls accept large footprints beyond the legacy cap and exact edges, rejecting one-centimetre overflow',()=>{
 const hall={width:6000,height:4000},booth={x:4500,y:3000,width:1500,height:1000};
 assert.equal(g.validMetricRect(booth,hall),true);assert.equal(g.validRect(booth),false);
 assert.equal(g.validMetricRect({...booth,x:4501},hall),false);
 assert.equal(g.validMetricRect({x:5999,y:3999,width:1,height:1},hall),true);
 assert.equal(g.validMetricRect({...booth,width:1500.1},hall),false);
});

test('oriented metric fields map back to canonical axes and match server half-up area rounding',()=>{
 assert.deepEqual(g.metricFootprint('3.15','4.30',90),{width:430,height:315});
 assert.deepEqual(g.canonicalFootprint('4.30','3.15',90),{footprint_width_m:'3.15',footprint_depth_m:'4.30'});
 assert.equal(g.metricArea('3.15','4.30'),'13.55');assert.equal(g.metricArea('3.01','4.01'),'12.07');
 const original={x:0,y:0,width:315,height:430},rotated=g.rotateRect(original,{width:2000,height:3000});
 assert.equal(rotated.width*rotated.height,original.width*original.height);
});

test('metric placement uses obstacle-edge intervals rather than scanning the hall area',()=>{
 let reads=0;const obstacle={get x(){reads++;return 0;},get y(){reads++;return 0;},get width(){reads++;return 999999;},get height(){reads++;return 999999;}};
 assert.equal(g.freeMetricPosition(1,1,[],[obstacle],{width:999999,height:999999}),null);assert(reads<30,'Fully blocked maximum hall must use bounded obstacle reads');
 assert.deepEqual(g.freeMetricPosition(300,400,[{x:0,y:0,width:300,height:400},{x:200,y:0,width:200,height:400}],[],{width:2000,height:3000}),{x:400,y:0,width:300,height:400});
 assert(g.rulerStep(999999)>=999999/25,'Metre ruler labels must remain bounded on large halls');
});

test('turning snap off permits exact one-centimetre gaps during metric placement',()=>{
 const obstacles=[{x:0,y:0,width:301,height:400}],hall={width:601,height:400};
 assert.equal(g.freeMetricPosition(300,400,obstacles,[],hall),null);
 assert.deepEqual(g.freeMetricPosition(300,400,obstacles,[],hall,1),{x:301,y:0,width:300,height:400});
});
