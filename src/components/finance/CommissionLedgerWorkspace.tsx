import {RecordSelect, Choices, useOptions} from '@/components/RecordSelect';
import {useEffect, useState} from 'react';
import {api, ApiError, label} from '@/crm/api';
import {useAuth} from '@/contexts/AuthContext';
import {Card, CardContent, CardHeader, CardTitle} from '@/components/ui/card';
import {Button} from '@/components/ui/button';
import {Input} from '@/components/ui/input';
import {Badge} from '@/components/ui/badge';
import {Dialog, DialogContent, DialogHeader, DialogTitle} from '@/components/ui/dialog';
import {toast} from '@/hooks/use-toast';

type Account = {gl_reconciled?:boolean;gl_write_enabled?:boolean;id:number;deal_id:number;deal:string;client:string;salesperson_id:number;salesperson:string;currency:string;status:string;rate:string|null;collected:string;net_collected:string;balances:Record<string,string>};
type Action = {id:string;kind:string;amount:string;status:string;reason:string;requested_by:number;details:Record<string,unknown>};
type Movement = {id:number;kind:string;salesperson_id:number;employee_name:string|null;policy_rate:string;policy_basis_rule:string;payment_id:number|null;payment_reference:string|null;workflow_request_id:number|null;version_id:number;effective_date:string;earned_delta:string;approved_delta:string;cash_paid_delta:string;cash_recovered_delta:string;offset_paid_delta:string;offset_recovered_delta:string};
type Statement = {data:Account[];page:number;last_page:number;total:number;totals_by_currency:Record<string,Record<string,string>>;page_totals_by_currency:Record<string,Record<string,string>>;activation:{new_deals:boolean;payouts:boolean;historical_baselines:boolean}};
type History = {account:Account;entries:Movement[];actions:Action[];page:number;last_page:number};
const fields = ['potential','earned','awaiting','approved','cash_paid','offset_paid','cash_recovered','offset_recovered','payable','outstanding','clawback'];
// Display exact decimal strings supplied by the server; no client-side financial arithmetic.
const amount = (value:string|undefined, currency:string) => `${value ?? '0.00'} ${currency}`;

export function CommissionLedgerWorkspace() {
  const {can, user} = useAuth();
  const [statement,setStatement] = useState<Statement|null>(null);
  const [history,setHistory] = useState<History|null>(null);
  const [error,setError] = useState('');
  const [busy,setBusy] = useState(false);
  const [page,setPage] = useState(1);
  const [currency,setCurrency] = useState('');
  const [employee,setEmployee] = useState('');
  const [event,setEvent] = useState('');
  const [from,setFrom] = useState('');
  const [to,setTo] = useState('');
  const [kind,setKind] = useState('');
  const [value,setValue] = useState('');
  const [reason,setReason] = useState('');
  const [reference,setReference] = useState('');
  const [method,setMethod] = useState('bank_transfer');
  const [date,setDate] = useState('');
  const [subject,setSubject] = useState('');
  const [target,setTarget] = useState('');
  const [reviewNote,setReviewNote] = useState('');
  const [requestKey,setRequestKey] = useState(() => crypto.randomUUID());
  const [requestFingerprint,setRequestFingerprint] = useState('');
  const targets = useOptions<Account>(kind==='offset' && history && subject
    ? 'commission-ledger?per_page=100&salesperson_id='+encodeURIComponent(subject)+'&currency='+encodeURIComponent(history.account.currency) : '');
  const filters = () => new URLSearchParams({page:String(page), ...(currency?{currency}:{}), ...(employee?{salesperson_id:employee}:{}), ...(event?{exhibition_id:event}:{})});
  const load = async () => {
    if(!can('commissions.view')) return;
    try {setStatement(await api<Statement>(`commission-ledger?${filters()}`));setError('');}
    catch(e) {if(e instanceof ApiError && e.status===503){setStatement(null);setError('');}else setError((e as Error).message);}
  };
  useEffect(() => {void load();}, [page,currency,employee,event]);
  const detail = async(id:number, historyPage=1) => {
    try {const query = new URLSearchParams({page:String(historyPage),...(from?{from}:{}),...(to?{to}:{})});const h=await api<History>(`commission-ledger/${id}/history?${query}`);setHistory(h);setTarget("");setSubject(String(h.account.salesperson_id));}
    catch(e){toast({title:'Commission statement unavailable',description:(e as Error).message,variant:'destructive'});}
  };
  const submit = async () => {
    if(!history || busy) return;
    setBusy(true);
    try {
      const body = {kind, account_id:history.account.id,salesperson_id:Number(subject), reason,
        ...(['approve','payout','recovery','offset'].includes(kind)?{amount:value}:{}),
        ...(['payout','recovery'].includes(kind)?{method,reference,paid_date:date}:{}),
        ...(kind==='offset'?{target_account_id:Number(target)}:{}), ...(kind==='attribution'?{new_salesperson_id:Number(target)}:{})};
      const fingerprint=JSON.stringify(body);
      const key=requestFingerprint && requestFingerprint!==fingerprint?crypto.randomUUID():requestKey;
      setRequestKey(key);setRequestFingerprint(fingerprint);
      await api('commission-ledger/requests','POST',{...body,idempotency_key:key});
      setRequestKey(crypto.randomUUID());setRequestFingerprint('');setReason('');setValue('');setReference('');
      await detail(history.account.id);await load();
      toast({title:'Requested independent review',description:'No commission movement is posted until another authorized reviewer approves.'});
    }catch(e){toast({title:'Commission request rejected',description:(e as Error).message,variant:'destructive'});}finally{setBusy(false);}
  };
  const review = async(action:Action, decision:string) => {
    if(!history || busy) return;setBusy(true);
    try {await api(`commission-ledger/requests/${action.id}/review`,'POST',{decision,review_note:reviewNote});await detail(history.account.id);await load();setReviewNote('');}
    catch(e){toast({title:'Review rejected',description:(e as Error).message,variant:'destructive'});}finally{setBusy(false);}
  };
  if(error) return <p role="alert" className="text-sm text-destructive">{error}</p>;
  if(!statement) return null;
  const availableKinds = [
    ...(can('commissions.ledger.request')?['approve']:[]),
    ...(can('commissions.ledger.pay') && statement.activation.payouts?['payout']:[]),
    ...(can('commissions.ledger.recover') && statement.activation.payouts?['recovery','offset']:[]),
    ...(can('commissions.ledger.adjust')?['attribution',...(statement.activation.new_deals?['activate']:[])]:[]),
  ].filter(k=>!history?.account.gl_reconciled||(history.account.gl_write_enabled&&['approve','payout','recovery'].includes(k)));
  return <Card>
    <CardHeader><CardTitle>Receipt-linked employee commission statement</CardTitle><p className="text-sm text-muted-foreground">Potential is a ceiling. Earned commission follows actual receipts. Approval, cash settlement, offsets and clawback remain separate. Historical records require a reviewed baseline.</p></CardHeader>
    <CardContent className="space-y-4">
      {can('commissions.view_all') && <p className="text-sm text-muted-foreground">Unfiltered balances cover each deal account across its approved historical attributions. Filter by employee for a personal statement; each movement retains its original employee and rate.</p>}
      <div className="flex flex-wrap gap-2">
        <select aria-label="Commission currency" className="h-10 rounded-md border bg-background px-3 text-sm" value={currency} onChange={e=>{setCurrency(e.target.value);setPage(1);}}>
          <option value="">All currencies</option>
          {['EGP','USD','EUR','SAR','AED'].map(code=><option key={code}>{code}</option>)}
        </select>
        <RecordSelect resource="exhibitions" placeholder="All exhibitions" aria-label="Commission exhibition" value={event} onChange={e=>{setEvent(e.target.value);setPage(1);}}/>
        {can('commissions.view_all') && <RecordSelect resource="users" placeholder="All employees" aria-label="Commission employee" value={employee} onChange={e=>{setEmployee(e.target.value);setPage(1);}}/>}
        <Button variant="outline" onClick={()=>void load()}>Refresh statement</Button>
      </div>
      {!statement.activation.payouts && <Badge variant="secondary">Live commission settlement inactive</Badge>}
      <div className="overflow-x-auto"><table className="w-full text-sm"><thead><tr>{['Deal / Client',can('commissions.view_all')&&!employee?'Current policy attribution':'Employee','Rate','Collected','Net collected',...fields,'History'].map(f=><th key={f} className="p-2 text-left whitespace-nowrap">{label(f)}</th>)}</tr></thead><tbody>
        {statement.data.map(a=><tr key={a.id} className="border-t"><td className="p-2">{a.deal}<br/>{a.client}<br/><Badge variant="outline">{a.status}</Badge></td><td className="p-2">{a.salesperson}</td><td className="p-2">{a.rate===null?'—':a.rate+'%'}</td><td className="p-2 whitespace-nowrap">{amount(a.collected,a.currency)}</td><td className="p-2 whitespace-nowrap">{amount(a.net_collected,a.currency)}</td>{fields.map(f=><td key={f} className="p-2 whitespace-nowrap">{amount(a.balances[f],a.currency)}</td>)}<td><Button variant="outline" size="sm" onClick={()=>void detail(a.id)}>Statement</Button></td></tr>)}
      </tbody></table></div>
      {statement.data.length===0 && <p className="text-sm text-muted-foreground">No authorized receipt-linked accounts match these filters. Legacy entitlements remain in the historical register.</p>}
      {Object.entries(statement.totals_by_currency).map(([c,totals])=><p key={c} className="text-sm">Filtered statement totals ({c}): earned {totals.earned}; cash paid {totals.cash_paid}; outstanding {totals.outstanding}; clawback {totals.clawback}.</p>)}
      <div className="flex items-center gap-2"><Button variant="outline" disabled={page<=1} onClick={()=>setPage(page-1)}>Previous</Button><span>{page} / {statement.last_page} · {statement.total} accounts</span><Button variant="outline" disabled={page>=statement.last_page} onClick={()=>setPage(page+1)}>Next</Button></div>
      <Dialog open={!!history} onOpenChange={open=>{if(!open)setHistory(null);}}><DialogContent className="max-w-6xl max-h-[90vh] overflow-y-auto"><DialogHeader><DialogTitle>{history?.account.deal} — commission history</DialogTitle></DialogHeader>
        {history && <div className="space-y-4">
          <p className="text-sm text-muted-foreground">Current balances are independent of the movement date filter. Opening recognition records historical state and is not a new receipt or payout.</p>
          <div className="flex flex-wrap gap-2"><Input aria-label="Commission movements from" type="date" value={from} onChange={e=>setFrom(e.target.value)}/><Input aria-label="Commission movements to" type="date" value={to} onChange={e=>setTo(e.target.value)}/><Button variant="outline" onClick={()=>void detail(history.account.id)}>Filter movements</Button></div>
          <div className="overflow-x-auto"><table className="w-full text-sm"><thead><tr>{['Date','Kind','Employee','Rate','Receipt','Adjustment','Policy version','Earned Δ','Approved Δ','Cash paid','Cash recovered','Offset paid','Offset recovered'].map(f=><th key={f} className="p-2 text-left whitespace-nowrap">{f}</th>)}</tr></thead><tbody>{history.entries.map(e=><tr key={e.id} className="border-t">{[e.effective_date,label(e.kind),e.employee_name??e.salesperson_id,e.policy_rate==null?'—':e.policy_rate+'%',e.payment_reference??e.payment_id??'—',e.workflow_request_id??'—',e.version_id,e.earned_delta,e.approved_delta,e.cash_paid_delta,e.cash_recovered_delta,e.offset_paid_delta,e.offset_recovered_delta].map((v,i)=><td key={i} className="p-2 whitespace-nowrap">{v}</td>)}</tr>)}</tbody></table></div>
          <div className="flex gap-2"><Button variant="outline" disabled={history.page<=1} onClick={()=>void detail(history.account.id,history.page-1)}>Previous movements</Button><Button variant="outline" disabled={history.page>=history.last_page} onClick={()=>void detail(history.account.id,history.page+1)}>Next movements</Button></div>
          {availableKinds.length>0 && <div className="space-y-2 border-t pt-4"><h3 className="font-medium">Request independent review</h3>
            <select aria-label="Commission command" className="w-full rounded-md border bg-background p-2" value={kind} onChange={e=>{setKind(e.target.value);setTarget("");}}><option value="">Choose reviewed command</option>{availableKinds.map(k=><option key={k} value={k}>{label(k)}</option>)}</select>
            <RecordSelect resource="users" placeholder="Choose employee" aria-label="Commission subject employee" value={subject} onChange={e=>{setSubject(e.target.value);setTarget("");}}/>
            {['approve','payout','recovery','offset'].includes(kind) && <Input aria-label="Commission request amount" placeholder="Amount, e.g. 5000.00" inputMode="decimal" value={value} onChange={e=>setValue(e.target.value)}/>}
            {['offset','attribution'].includes(kind) && (kind==='offset' ?
              <Choices aria-label="Target account" placeholder="Choose target account" value={target}
                loading={targets.loading} error={targets.error} retry={targets.retry}
                options={targets.rows.filter(a=>a.id!==history.account.id && a.status==='active').map(a=>({id:a.id,name:[a.deal,a.client,a.currency].join(' · ')}))}
                onChange={e=>setTarget(e.target.value)}/> :
              <RecordSelect resource="users" activeOnly salesOnly aria-label="New future employee" placeholder="Choose future employee" value={target} onChange={e=>setTarget(e.target.value)}/>)}
            {['payout','recovery'].includes(kind) && <><select aria-label="Settlement method" className="w-full rounded-md border bg-background p-2" value={method} onChange={e=>setMethod(e.target.value)}>{['bank_transfer','cash','card','cheque'].map(m=><option key={m} value={m}>{label(m)}</option>)}</select><Input aria-label="Settlement reference" placeholder="Verified settlement reference" value={reference} onChange={e=>setReference(e.target.value)}/><Input aria-label="Settlement date" type="date" value={date} onChange={e=>setDate(e.target.value)}/></>}
            <Input aria-label="Commission audit reason" placeholder="Audit reason (at least 8 characters)" value={reason} onChange={e=>setReason(e.target.value)}/><Button disabled={busy||reason.trim().length<8||!availableKinds.includes(kind)} onClick={()=>void submit()}>Request review</Button>
          </div>}
          {history.actions.length>0 && <div className="space-y-2 border-t pt-4"><h3 className="font-medium">Reviewed commands</h3><Input aria-label="Commission review note" placeholder="Independent review note" value={reviewNote} onChange={e=>setReviewNote(e.target.value)}/>{history.actions.map(a=><div key={a.id} className="rounded-md border p-3 space-y-2"><p>{label(a.kind)} · {amount(a.amount,history.account.currency)} · {a.status}</p><p className="text-sm">{a.reason}</p><dl className="text-sm space-y-1">{Object.entries(a.details).map(([key,value])=><div key={key}><dt className="font-medium">{label(key)}</dt><dd className="break-all">{typeof value==='object'?JSON.stringify(value):String(value)}</dd></div>)}</dl>{a.status==='pending' && can('commissions.ledger.review') && a.requested_by!==Number(user?.id) && <div className="flex gap-2"><Button disabled={busy||reviewNote.trim().length<8} onClick={()=>void review(a,'approved')}>Approve reviewed command</Button><Button variant="outline" disabled={busy||reviewNote.trim().length<8} onClick={()=>void review(a,'rejected')}>Reject</Button></div>}</div>)}</div>}
        </div>}
      </DialogContent></Dialog>
    </CardContent>
  </Card>;
}
