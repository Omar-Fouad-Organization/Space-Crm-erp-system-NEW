import {execFileSync} from 'node:child_process';
import test from 'node:test';import assert from 'node:assert/strict';
import {installmentTiming,amountBreakdown,linkedBoothDeal,moneyGroups,totalsLabel,exhibitionProjection,dashboardProjection,dashboardRecords,metricLabel,dealPricingPreview} from '../src/lib/commercialViews.ts';

test('commission preview uses negotiated net without VAT and retains the legacy basis when inactive',()=>{
 assert.deepEqual(dealPricingPreview('1000','10','14','5',true),{discount_amount:'100.00',tax_amount:'126.00',total_amount:'1026.00',commission_amount:'45.00'});
 assert.equal(dealPricingPreview('1000','10','14','5',false).commission_amount,'50.00');
});
test('pricing preview uses minor-unit HALF_UP and refuses malformed inputs',()=>{
 assert.deepEqual(dealPricingPreview('0.05','10','14','50',true),{discount_amount:'0.01',tax_amount:'0.01',total_amount:'0.05',commission_amount:'0.02'});
 assert.equal(dealPricingPreview('1.005','0','0','5',true),null);
 assert.equal(dealPricingPreview('100','101','0','5',true),null);
});
test('a cancelled historical booth deal cannot replace the live client relationship',()=>{
 const rows=[{id:1,booth_id:'9',stage:'canceled',client_id:71},{id:2,booth_id:'9',stage:'closed_won',client_id:72},{id:3,booth_id:'10',stage:'talking',client_id:73}];
 assert.equal(linkedBoothDeal({id:9},rows).client_id,72);assert.equal(linkedBoothDeal({id:11},rows),undefined);
});
test('exhibition revenue preserves currency groups and distinct booth/sponsor organizations',()=>{
 const deals=[{id:1,exhibition_id:5,stage:'closed_won',deal_type:'booth',client_id:7,deal_value:1000,currency:'EGP'},{id:2,exhibition_id:5,stage:'closed_won',deal_type:'booth',client_id:7,deal_value:123.45,currency:'USD'},{id:3,exhibition_id:5,stage:'closed_won',deal_type:'sponsorship',client_id:8,deal_value:50,currency:'USD'},{id:4,exhibition_id:6,stage:'closed_won',client_id:9,deal_value:9999,currency:'USD'}];
 const result=exhibitionProjection({id:'5'},[{exhibition_id:5,status:'Sold'},{exhibition_id:6,status:'Reserved'}],deals);
 assert.deepEqual(result.totalRevenue,{EGP:1000,USD:173.45});assert.equal(result.exhibitors,1);assert.equal(result.sponsors,1);assert.equal(result.bookedBooths,1);
 assert.match(totalsLabel(result.totalRevenue),/EGP/);assert.match(totalsLabel(result.totalRevenue),/\$173\.45/);
});
test('redacted money and unrecorded analytics never become invented zero totals',()=>{
 assert.equal(moneyGroups([{currency:'USD'}]),null);assert.equal(totalsLabel(null),'Not available');assert.equal(metricLabel(undefined),'Not recorded');assert.equal(metricLabel(0),'0');assert.equal(metricLabel(null,'/5.0'),'Not recorded');
});

test('booth summary retains EGP, USD and fractional amounts without conversion or an invented currency',()=>{
 const booths=[{total_price:'1000.25',currency:'EGP'},{total_price:'2000.10',currency:'EGP'},{total_price:'12.05',currency:'USD'},{total_price:'0.10',currency:'USD'},{total_price:'0.20',currency:'USD'}];
 const totals=moneyGroups(booths,'total_price');
 assert.deepEqual(totals,{EGP:3000.35,USD:12.35});
 assert.equal(totalsLabel(totals),'EGP\u00a03,000.35 · $12.35');
 assert.equal(totalsLabel(moneyGroups([{total_price:50}],'total_price')),'Not available');
 assert.equal(totalsLabel(moneyGroups([{total_price:null,currency:'EGP'}],'total_price')),'Not available');
 assert.equal(totalsLabel(moneyGroups([],'total_price')),'No recorded revenue');
});
test('cash trend includes current receipts and corrections for an older deal and excludes other events/currencies',()=>{
 const raw={meta:{settings:{currency:'EGP'}},deals:[{id:'1',exhibition_id:'2',created_at:'2020-01-01',stage:'closed_won',deal_value:100,currency:'EGP'},{id:'2',exhibition_id:'3',created_at:'2026-11-01',stage:'talking',deal_value:800,currency:'USD'}],payments:[{deal_id:'1',paid_date:'2026-11-02',amount:'100.25',currency:'EGP'},{deal_id:'1',paid_date:'2026-11-03',amount:'-10.25',currency:'EGP'},{deal_id:'2',paid_date:'2026-11-03',amount:'900',currency:'USD'}]};
 const result=dashboardProjection(raw,'2','2026-10-01');assert.equal(result.deals.length,0);assert.deepEqual(result.revenueData,[{month:'2026-11',revenue:90,deals:0}]);
});
test('a payment reader without finance report capability still loads the nonfinancial dashboard',async()=>{
 const calls=[];const meta={resources:{deals:{},clients:{},payments:{}},authorization:{permissions:{'finance.view':{allowed:false}}}};
 const data=await dashboardRecords(meta,async name=>{calls.push(name);return [{id:1}];},async()=>{throw Error('Forbidden finance request');});
 assert.equal(data.deals.length,1);assert.deepEqual(calls,['deals','clients']);assert.equal(data.canCash,false);
});
import fs from 'node:fs';
test('active commercial detail and dashboard routes consume the corrected projections',()=>{
 assert.match(fs.readFileSync('src/pages/BoothDetail.tsx','utf8'),/linkedBoothDeal/);
 assert.match(fs.readFileSync('src/pages/ExpoDetail.tsx','utf8'),/exhibitionProjection/);
 assert.match(fs.readFileSync('src/pages/Dashboard.tsx','utf8'),/dashboardRecords/);
 assert.match(fs.readFileSync('src/pages/BoothsPage.tsx','utf8'),/moneyGroups\(booths, 'total_price'\)/);
 assert.match(fs.readFileSync('src/pages/BoothsPage.tsx','utf8'),/totalsLabel\(stats.totalRevenue\)/);
 assert.match(fs.readFileSync('src/pages/BoothsPage.tsx','utf8'),/overflowWrap: 'anywhere'/);
 for(const p of ['BoothDetail','ExpoDetail'])assert.doesNotMatch(fs.readFileSync('src/pages/'+p+'.tsx','utf8'),/currency: 'USD'/);
});

test('commercial projection repairs preserve original classes and field structure',()=>{
 for(const name of ['Dashboard','BoothDetail','ExpoDetail','Sponsorship','BoothsPage']){const path='src/pages/'+name+'.tsx';const before=execFileSync('git',['show','8533075f5c759eb1b531ecd9b7211c1141415ffc:'+path],{encoding:'utf8'});assert.deepEqual(fs.readFileSync(path,'utf8').match(/className="[^"]*"/g),before.match(/className="[^"]*"/g),path);}
});

test('receipt analysis separates currencies and flags missing values without inventing data',()=>{
 const rows=[{period:'2026-01',currency:'EGP',amount:'10.10'},{period:'2026-01',currency:'EGP',amount:'2.20'},{period:'2026-01',currency:'USD',amount:40}];
 const result=amountBreakdown(rows,r=>r.period,'amount');
 assert.equal(result.length,1);
 assert.equal(result[0].count,3);
 assert.match(result[0].total,/12\.30.*40\.00/);
 assert.deepEqual(amountBreakdown([],()=>'', 'amount'),[]);
 assert.equal(amountBreakdown([{amount:5}],()=>'', 'amount')[0].total,'Not available');
});
test('installment urgency follows server balances and civil dates, including partial, credited and non-won schedules',()=>{
 const timing=(day,extra={})=>installmentTiming({due_date:'2026-12-'+day,remaining_amount:10,payment_status:'Pending',...extra},'2026-12-01');
 assert.deepEqual(timing('01'),{days_until_due:0,urgency_status:'Due Soon'});
 assert.equal(timing('08').urgency_status,'Due Soon');
 assert.equal(timing('09').urgency_status,'Upcoming');
 assert.equal(timing('31').urgency_status,'Upcoming');
 assert.equal(timing('08',{due_date:'2027-01-01'}).urgency_status,'Future');
 assert.equal(timing('08',{due_date:'2026-11-30',payment_status:'Overdue'}).urgency_status,'Overdue');
 for(const extra of [{remaining_amount:0},{won:false},{due_date:null}]) assert.deepEqual(timing('08',extra),{days_until_due:null,urgency_status:undefined});
});

test('receipt actions keep native modal focus ownership with the details or record dialog',()=>{
 const page=fs.readFileSync('src/pages/Payments.tsx','utf8');
 assert.equal(page.match(/<DropdownMenu modal=\{false\}>/g)?.length,2);
 assert.ok(!/Mark as Pending|Delete Payment|Edit Payment|PAY-2026|155000/.test(page));
 assert.match(page,/payment_schedule_id:.*payment_schedule_id/);
 assert.match(page,/max=\{installment\?\.remaining_amount\}/);
});
test('client creation and editing share country choices, including Egypt',async()=>{
 const {countries}=await import('../src/lib/clientCountries.ts');
 assert.ok(countries.some(c=>c.code==='EG' && c.name==='Egypt'));
 for(const dialog of ['CreateClientDialog','EditClientDialog'])assert.ok(fs.readFileSync('src/components/forms/'+dialog+'.tsx','utf8').includes('@/lib/clientCountries'));
});
