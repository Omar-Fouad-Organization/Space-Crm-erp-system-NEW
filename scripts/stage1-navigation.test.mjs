import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import ts from 'typescript';
import {execFileSync} from 'node:child_process';
const access=await import('data:text/javascript;base64,'+Buffer.from(ts.transpileModule(fs.readFileSync('src/auth/access.ts','utf8'),{compilerOptions:{module:ts.ModuleKind.ESNext}}).outputText).toString('base64'));
test('both invoice routes require the authoritative invoice permission',()=>{
  for(const path of ['/invoices','/invoices/123'])assert.equal(access.routePermission(path),'invoices.view');
  assert.match(fs.readFileSync('src/contexts/AuthContext.tsx','utf8'),/invoices:'invoices\.view'/);
  assert.match(fs.readFileSync('src/components/layout/Sidebar.tsx','utf8'),/name: 'Invoices', path: '\/invoices'.*page: 'invoices'/);
});
test('readiness navigation preserves the original exhibition layouts and fields',()=>{
  for(const name of ['Expos','ExpoDetail']){
    const path='src/pages/'+name+'.tsx',before=execFileSync('git',['show','ec1cadb526b0e7757a5e81580a912ce8f4a93b41:'+path],{encoding:'utf8'}),current=fs.readFileSync(path,'utf8');
    const classes=current.match(/className="[^"]*"/g);if(name==='Expos')classes.splice(classes.indexOf('className="p-0 h-auto"'),1);
    assert.deepEqual(classes,before.match(/className="[^"]*"/g),path);
  }
});
