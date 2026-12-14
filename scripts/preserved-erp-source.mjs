import fs from 'node:fs';
import {createHash} from 'node:crypto';
import assert from 'node:assert/strict';
// Operational QA. Pin every byte of the reviewed navigation, data bindings,
// receipt register, empty states and contextual action repairs. Earlier source
// rules continue to apply to pages untouched by this review.
const operationalQa = {
  "src/components/layout/Layout.tsx": "24f474e7a1ec17e4cbdb79057861349e7516d46163c779a3483f0d3855cc6404",
  "src/pages/BoothDetail.tsx": "3ea3d037edc79c75946417e2a8c11f3e08a2f528ab5990adce024dd648b5d702",
  "src/pages/BoothsPage.tsx": "8564fdf2b9dc1242026a6b5cb4975d324684997f437c6dc89694112e48fd0c72",
  "src/pages/ClientDetails.tsx": "d1a068ad9088c31df5795d210b071fe745edde9678084498155c5468ade9de9e",
  "src/pages/Clients.tsx": "21a92c9b9eb673815d814e09b62efe88e39c01b710f68c2748dee5fb70421fe0",
  "src/pages/CommissionsPage.tsx": "28bee9a28ef69ade37be04692a80569d747f119a3e12c655f5158cc625a331fe",
  "src/pages/Dashboard.tsx": "0b5ff78420ed303b54eef15a0b0207feb31eae1ce4f10355fcc36e978a578e54",
  "src/pages/DealDetailPage.tsx": "b56cb1f4060af7828d0457fe0265be866d3c11eec88838be2f249d0e4fc955cb",
  "src/pages/DealsPage.tsx": "c57e9e9a46cb209abf3cbf90865cc44466129403652ba3587df5791dc996c2a4",
  "src/pages/Documents.tsx": "2044a2839a3a42ce346de10f10733e0f4e44adcf5529dff6a833533a1f802b15",
  "src/pages/Exhibitors.tsx": "8784e01e33fe636ce5c90774c3c6d4795b23e6d06c7c9a2d19f67104ab2dea01",
  "src/pages/ExpoDetail.tsx": "c16a01395fa51d7c68422423375bf845ab78310ed79b452e51b7329a10c433ec",
  "src/pages/Expos.tsx": "0f666f40af7869bdeae04efd9f6ee20a91f5deb73f42b5ee58c23b083a906fed",
  "src/pages/FinancePage.tsx": "99818bc0b9375aa183836a6f5cb9c576ad705065a8e29004f89e19cf3c0af5dd",
  "src/pages/Meetings.tsx": "d0913a667ede35c2eb2210916edd8e12ca9dc3a95da2a9346ad6a453869bc002",
  "src/pages/NotFound.tsx": "1cc7f39d530672f11ef5a329f043e76dbc3113572fc17213c0f9aa5c11adb338",
  "src/pages/Payments.tsx": "21d89327be4f6761de763ce162a1aeaeda3eda066d7326496ccac000093db787",
  "src/pages/Sponsorship.tsx": "31e1cf268d62886260062e68569a8e62c69d9ed3a284faeba7a239c5a9212e1b",
  "src/pages/TasksPage.tsx": "efc10aba48d61b1a1ce44070cd5269132d0119b484503560c957272a88b8c077",
  "src/pages/WorkspacePages.tsx": "21f306a1bfbabdbb2d871c9aa21a8e5c1a825a2ae85a095325754ce37d1fcc32",
  "src/index.css": "4895fb37beef65ebd76a07755b7cb4ab5f7fffa4cce7eb8a8f332447d9b3e44b"
};
export function expectedPreservedSource(path, before) {
  if(operationalQa[path]){
    const current=fs.readFileSync(path,'utf8').replaceAll('\r\n','\n');
    assert.equal(createHash('sha256').update(current).digest('hex'),operationalQa[path],'Unreviewed ERP source change: '+path);
    return current;
  }
  // User-requested floor-plan editor replaces only the legacy SVG and numeric placement form.
  if (path === 'src/pages/WorkflowWorkspace.tsx') {
    let expected="import FloorplanWorkspace from '@/components/floorplan/FloorplanWorkspace';\n"+before;
    expected=expected.replace('<PhysicalFloorplan','<FloorplanWorkspace');
    expected=expected.replace('                    exhibitions={list("exhibitions")}\n                  />','                    exhibitions={list("exhibitions")}\n                    onInventoryChange={load}\n                  />');
    // Only won deals are eligible for commission exceptions. Preserve the other request lists.
    const dealPicker = 'ref("deal_id", "Related Deal", list("deals"))';
    assert.equal(expected.split(dealPicker).length, 2);
    expected = expected.replace(dealPicker, `ref("deal_id", "Related Deal", list("deals").filter(d => kind !== 'commission_rate' || d.source_stage === 'closed_won'))`);
    const start=expected.indexOf('                  <ActionForm\n                    title="Position Booth on Floor Plan"');
    const end=expected.indexOf('                  <ActionForm\n                    title="Set Reservation Expiry"',start);
    assert.ok(start>=0&&end>start,'Original floor-plan numeric form anchor');
    expected=expected.slice(0,start)+expected.slice(end);
    const tail=expected.indexOf('\nfunction PhysicalFloorplan(');assert.ok(tail>=0,'Original floor-plan SVG anchor');
    return expected.slice(0,tail).trimEnd()+'\n';
  }

  return before;
}
