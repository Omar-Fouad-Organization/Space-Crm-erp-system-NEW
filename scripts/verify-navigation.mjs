import fs from 'node:fs';
import assert from 'node:assert/strict';
import ts from 'typescript';
const source=p=>ts.createSourceFile(p,fs.readFileSync(p,'utf8'),ts.ScriptTarget.Latest,true,ts.ScriptKind.TSX);
const routes=new Set(['/']);const app=source('src/App.tsx');
function visitRoute(n){if(ts.isJsxSelfClosingElement(n)||ts.isJsxOpeningElement(n)){if(n.tagName.getText(app)==='Route')for(const a of n.attributes.properties)if(ts.isJsxAttribute(a)&&a.name.getText(app)==='path'&&a.initializer&&ts.isStringLiteral(a.initializer))routes.add('/'+a.initializer.text.replace(/^\//,''));}ts.forEachChild(n,visitRoute);}visitRoute(app);
const sidebar=source('src/components/layout/Sidebar.tsx');const destinations=[];
function visitMenu(n){if(ts.isPropertyAssignment(n)&&n.name.getText(sidebar)==='path'&&ts.isStringLiteral(n.initializer))destinations.push(n.initializer.text);ts.forEachChild(n,visitMenu);}visitMenu(sidebar);
const expectedDestinations=[
  "/",
  "/clients",
  "/deals",
  "/expos",
  "/booths",
  "/sponsorship",
  "/exhibitors",
  "/payments",
  "/invoices",
  "/finance",
  "/accounting",
  "/commissions",
  "/proposals",
  "/meetings",
  "/hr",
  "/users",
  "/contracts",
  "/tasks",
  "/chat",
  "/tickets",
  "/analytics",
  "/advanced",
  "/notifications",
  "/settings",
  "/performance",
  "/b2b/overview",
  "/b2b/qualification",
  "/b2b/profiles",
  "/b2b/matches",
  "/b2b/scheduler",
  "/b2b/results",
  "/submissions",
  "/buyers",
  "/visitors",
  "/registration-controls",
  "/registration-delivery",
  "/website"
];
assert.deepEqual([...destinations].sort(),expectedDestinations.sort(),'All operational routes remain available after retiring two UI showcases and consolidating duplicate diagnostics.');
assert.equal(new Set(destinations).size,destinations.length,'No duplicated navigation destinations.');
for(const path of ['/modern-delete','/design']) assert.ok(!routes.has(path) && !destinations.includes(path));
for(const path of [...destinations,'/profile','/search','/help'])assert.ok((routes.has(path)||path.startsWith('/website')&&routes.has('/website/:section?')||path.startsWith('/b2b/')&&routes.has('/b2b/:section?')),`No React route for ${path}`);
console.log(`PASS: all ${destinations.length} sidebar destinations and profile, search, and help have routes.`);
