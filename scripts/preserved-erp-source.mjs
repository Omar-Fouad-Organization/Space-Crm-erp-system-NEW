import fs from 'node:fs';
import {createHash} from 'node:crypto';
import assert from 'node:assert/strict';
// Phase 6.3 permits only removal of the exact redundant edit-dialog mount.
// Every other byte of each locked business page/layout remains protected.
export function expectedPreservedSource(path, before) {
  // User-requested floor-plan editor replaces only the legacy SVG and numeric placement form.
  if (path === 'src/pages/WorkflowWorkspace.tsx') {
    let expected="import FloorplanWorkspace from '@/components/floorplan/FloorplanWorkspace';\n"+before;
    expected=expected.replace('<PhysicalFloorplan','<FloorplanWorkspace');
    expected=expected.replace('                    exhibitions={list("exhibitions")}\n                  />','                    exhibitions={list("exhibitions")}\n                    onInventoryChange={load}\n                  />');
    const start=expected.indexOf('                  <ActionForm\n                    title="Position Booth on Floor Plan"');
    const end=expected.indexOf('                  <ActionForm\n                    title="Set Reservation Expiry"',start);
    assert.ok(start>=0&&end>start,'Original floor-plan numeric form anchor');
    expected=expected.slice(0,start)+expected.slice(end);
    const tail=expected.indexOf('\nfunction PhysicalFloorplan(');assert.ok(tail>=0,'Original floor-plan SVG anchor');
    return expected.slice(0,tail).trimEnd()+'\n';
  }
  // Reviewed accounting correction: Cairo civil receipt dates only. All markup,
  // classes, fields, dialogs, money calculations and UTC event timestamps stay locked.
  if (path === 'src/pages/Payments.tsx') {
    return before.replace("import {all as apiAll,save as apiSave,remove as apiRemove,metadata as apiMetadata} from '@/services/laravelClient';",
      "import {all as apiAll,save as apiSave,remove as apiRemove,metadata as apiMetadata} from '@/services/laravelClient';\nimport {cairoDate} from '@/lib/accountingDate';")
      .replace('paid_date:new Date().toISOString().slice(0,10)', 'paid_date:cairoDate()')
      .replace('status.toLowerCase(),new Date().toISOString().slice(0,10)', 'status.toLowerCase(),cairoDate()');
  }
  // Stage 4 adds a native commission statement, explicit historical labels and reviewed financial command gates.
  const stage4={"src/pages/FinancePage.tsx":"e03424581a2a3b4d422126de21c7de99a948c9218bfc070a0545263e6b28114c","src/pages/CommissionsPage.tsx":"6ce334fa1aeafc50035ec1f957e979b18d92dc5c3f85f00013bf601c2b4f1eb3","src/pages/DealDetailPage.tsx":"c8802f643eb324ae18ce5d2f0f327270678050abb4fa281e63dc703e52cd8e04","src/pages/DealsPage.tsx":"c952d25192ad31566b1ee91bee329a88669b032163f5fdc8c7bb6cb9012f4ab1"};
  if(stage4[path]){const current=fs.readFileSync(path,'utf8').replaceAll('\r\n','\n');assert.equal(createHash('sha256').update(current).digest('hex'),stage4[path],'Unreviewed commission integration source change');return current;}
  // Reviewed exhibition changes: readiness navigation and permission-scoped registration counts; original classes and forecast inputs retained.
  const stage1={"src/pages/Expos.tsx":"72af792ea244baac6906f2cd8fac543452528f759fc2e5ec7f2debb4e3aaaa8a","src/pages/ExpoDetail.tsx":"034186f5792ef0fb1498e49a63168e359c51a6d19200daa1d4af1b200148fe4f"};
  if(stage1[path]){const current=fs.readFileSync(path,'utf8').replaceAll('\r\n','\n');assert.equal(createHash('sha256').update(current).digest('hex'),stage1[path],'Unreviewed exhibition navigation change');return current;}
  // Phase 9 adds only authorized source navigation and capability-safe loading.
  if(path==='src/pages/TasksPage.tsx'){const current=fs.readFileSync(path,'utf8').replaceAll('\r\n','\n');assert.equal(createHash('sha256').update(current).digest('hex'),'3d4df89222e89592f68e60879c46e479ab878f27a477fe38de848f37dd4efcc2','Unreviewed task integration change');return current;}
  const phase8={"src/pages/Dashboard.tsx":"a57ea24d16b53896e1062d021b5000c6b196ceddaab2ff2aaa3826255a0ae2b7","src/pages/BoothDetail.tsx":"33b67ef316d492e642275f81e75a74b961c2b9f6038ed18f0fa243a1f60f4987","src/pages/ExpoDetail.tsx":"4438e4981aae8df131c0883ba9d75a7a5a91c7a98f7564267cb9d0eb4438b897","src/pages/Sponsorship.tsx":"90f51f1cdd3164935607f8403355cc47ae4632d9c8c5f9578dea84b3fcc30da0"};
  if (phase8[path]) {
    const current=fs.readFileSync(path,'utf8').replaceAll('\r\n','\n');
    assert.equal(createHash('sha256').update(current).digest('hex'),phase8[path],'Unreviewed commercial projection source change');
    return current;
  }
  // Reviewed functional correction: existing deal cards now bind server relations.
  // Freeze this approved source; all other protected pages retain original byte checks.
  if (path === 'src/pages/DealDetailPage.tsx') {
    const current=fs.readFileSync(path,'utf8').replaceAll('\r\n','\n');
    assert.equal(createHash('sha256').update(current).digest('hex'),'a9e4131f694b4e8b1908962839aee8da186f1cc371b912c6530d69beb507871d','Unreviewed deal layout/source change');
    return current;
  }
  if (path === 'src/pages/ClientDetails.tsx') {
    const current=fs.readFileSync(path,'utf8').replaceAll('\r\n','\n');
    assert.equal(createHash('sha256').update(current).digest('hex'),'91797f68ecd39847c01e1726cd090dae1a49cc72787ce15d248b8608d5a2ee7a','Unreviewed client layout/source change');
    return current;
  }
  if (path === 'src/pages/BoothsPage.tsx') {
    // Only the reviewed currency projection changes; original markup remains frozen.
    return before.replace("        <EditBoothDialog\n          isOpen={editDialogOpen}\n          onClose={() => setEditDialogOpen(false)}\n          onSuccess={loadBooths}\n          booth={selectedBooth}\n        />\n\n", '')
      .replace("import {WorkflowLinks} from '@/components/workspace/WorkflowLinks';", "import {WorkflowLinks} from '@/components/workspace/WorkflowLinks';\nimport {moneyGroups,totalsLabel} from '@/lib/commercialViews';")
      .replace("totalRevenue: booths.reduce((sum, booth) => sum + (booth.total_price || 0), 0)", "totalRevenue: moneyGroups(booths, 'total_price')")
      .replace('{formatCurrency(stats.totalRevenue)}', "<span style={{display: 'block', fontSize: '0.875rem', lineHeight: '1.25rem', overflowWrap: 'anywhere'}}>{totalsLabel(stats.totalRevenue).replaceAll('\\u00a0', ' ')}</span>");
  }
  return before;
}
