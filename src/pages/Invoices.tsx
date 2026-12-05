import {useEffect, useState} from 'react';
import {Link, useNavigate, useParams} from 'react-router-dom';
import {api} from '@/crm/api';
import {all, type LegacyRecord} from '@/services/laravelClient';
import {useAuth} from '@/contexts/AuthContext';
import {useRecordOptions} from '@/hooks/useRecordOptions';
import {moneyLabel} from '@/lib/commercialViews';
import {Button} from '@/components/ui/button';
import {Input} from '@/components/ui/input';
import {Label} from '@/components/ui/label';
import {Textarea} from '@/components/ui/textarea';
import {Card, CardContent, CardHeader, CardTitle} from '@/components/ui/card';
import {Badge} from '@/components/ui/badge';
import {Table, TableBody, TableCell, TableHead, TableHeader, TableRow} from '@/components/ui/table';
import {Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle} from '@/components/ui/dialog';

export default function Invoices() {
  const {id} = useParams();
  const navigate = useNavigate();
  const {can} = useAuth();
  const [rows, setRows] = useState<LegacyRecord[]>([]), [detail, setDetail] = useState<LegacyRecord>();
  const [loading, setLoading] = useState(true), [error, setError] = useState(''), [refresh, setRefresh] = useState(0);
  const [search, setSearch] = useState(''), [status, setStatus] = useState(''), [currency, setCurrency] = useState(''), [event, setEvent] = useState('');
  const [open, setOpen] = useState(false), [saving, setSaving] = useState(false), [saveError, setSaveError] = useState('');
  const [form, setForm] = useState({name:'', deal_id:'', due_date:'', notes:''});
  const deals = useRecordOptions('deals', open && can('deals.view'));
  const selectedDeal = deals.find(row => String(row.id) === form.deal_id);
  useEffect(() => {
    let active = true; setLoading(true); setError(''); setDetail(undefined);
    const load = id ? api<{data:LegacyRecord}>('records/invoices/'+id).then(result => {if(active) setDetail(result.data);})
      : all('invoices').then(result => {if(active) setRows(result);});
    load.catch(error => {if(active) setError(error.message);}).finally(() => {if(active) setLoading(false);});
    return () => {active=false;};
  }, [id, refresh]);
  const relation = (row:LegacyRecord, field:string, path:string, permission:string) => row[field] != null && can(permission)
    ? <Link className="text-primary underline" to={path+'/'+row[field]}>{row[field+'_label'] || 'View record'}</Link> : <span>Restricted</span>;
  const filtered = rows.filter(row => (!status || row.status===status) && (!currency || row.currency===currency)
    && (!event || String(row.exhibition_id)===event) && [row.name,row.client_id_label,row.deal_id_label,row.exhibition_id_label].some(value => String(value||'').toLowerCase().includes(search.trim().toLowerCase())));
  const currencies = [...new Set(rows.map(row => row.currency).filter(Boolean))].sort();
  const events = [...new Map(rows.filter(row => row.exhibition_id != null).map(row => [String(row.exhibition_id),row.exhibition_id_label])).entries()];
  async function create(e:React.FormEvent) {
    e.preventDefault(); if(saving) return; setSaving(true); setSaveError('');
    try {const result=await api<{data:LegacyRecord}>('records/invoices','POST',{...form,deal_id:Number(form.deal_id)});setOpen(false);navigate('/invoices/'+result.data.id);}
    catch(error) {setSaveError((error as Error).message);} finally {setSaving(false);}
  }
  return <div className="space-y-6 min-w-0">
    <div className="flex flex-wrap items-center justify-between gap-3">
      <div><h1 className="text-3xl font-semibold text-crm-primary-text">{id?'Invoice details':'Invoices'}</h1><p className="text-crm-secondary-text mt-1">Deal-linked invoice records and current payment balances.</p></div>
      <div className="flex flex-wrap gap-2">{id && <Button variant="outline" onClick={() => navigate('/invoices')}>Back to invoices</Button>}
        <Button variant="outline" onClick={() => setRefresh(value => value+1)}>Refresh</Button>
        {can('invoices.create') && can('deals.view') && <Button onClick={() => {setForm({name:'',deal_id:'',due_date:'',notes:''});setSaveError('');setOpen(true);}}>Create invoice</Button>}
      </div>
    </div>
    {error && <p role="alert" className="text-destructive">{error}</p>}
    {loading ? <p role="status">Loading invoices…</p> : !error && (id ? detail && <Card><CardHeader><CardTitle>{detail.name}</CardTitle></CardHeader><CardContent className="space-y-5">
      <dl className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-5">
        {[
          ['Invoice reference',detail.name],['Client',relation(detail,'client_id','/clients','clients.view')],['Deal',relation(detail,'deal_id','/deals','deals.view')],
          ['Exhibition',relation(detail,'exhibition_id','/expos','exhibitions.view')],['Amount',moneyLabel(detail.amount,detail.currency)],['Currency',detail.currency || 'Not available'],
          ['Due date',detail.due_date],['Net paid',moneyLabel(detail.paid_amount,detail.currency)],['Approved credits',moneyLabel(detail.credit_amount,detail.currency)],
          ['Outstanding balance',moneyLabel(detail.remaining_amount,detail.currency)],['Status',detail.status==='paid'?'Paid':'Outstanding'],
        ].map(([label,value]) => <div key={String(label)}><dt className="text-sm text-muted-foreground">{label}</dt><dd className="font-medium break-words">{value}</dd></div>)}
      </dl><div><h2 className="font-medium">Notes</h2><p className="whitespace-pre-wrap break-words">{detail.notes || 'No notes recorded.'}</p></div>
      <p className="text-sm text-muted-foreground">Amounts, approved credits, net payments and status follow the linked deal. This is an internal invoice record.</p>
    </CardContent></Card> : <>
      <Card><CardContent className="pt-6 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        <div><Label htmlFor="invoice-search">Search invoices</Label><Input id="invoice-search" placeholder="Reference, client, deal or exhibition" value={search} onChange={e => setSearch(e.target.value)}/></div>
        <label className="space-y-2">Status<select aria-label="Invoice status" className="crm-input w-full h-10 rounded-md border bg-background px-3" value={status} onChange={e => setStatus(e.target.value)}><option value="">All statuses</option><option value="paid">Paid</option><option value="outstanding">Outstanding</option></select></label>
        <label className="space-y-2">Currency<select aria-label="Invoice currency" className="crm-input w-full h-10 rounded-md border bg-background px-3" value={currency} onChange={e => setCurrency(e.target.value)}><option value="">All currencies</option>{currencies.map(value => <option key={value}>{value}</option>)}</select></label>
        <label className="space-y-2">Exhibition<select aria-label="Invoice exhibition" className="crm-input w-full h-10 rounded-md border bg-background px-3" value={event} onChange={e => setEvent(e.target.value)}><option value="">All exhibitions</option>{events.map(([key,value]) => <option key={key} value={key}>{value}</option>)}</select></label>
      </CardContent></Card>
      <Card><CardContent className="p-0 min-w-0 overflow-hidden">
        {!filtered.length ? <p className="p-6 text-muted-foreground">{rows.length?'No invoices match these filters.':'No invoices recorded. Create an invoice from an authorized linked deal.'}</p> :
        <div className="overflow-x-auto"><Table><TableHeader><TableRow>{['Reference','Client','Deal','Exhibition','Amount','Currency','Due date','Net paid','Outstanding','Status'].map(name => <TableHead key={name} className="whitespace-nowrap">{name}</TableHead>)}</TableRow></TableHeader>
          <TableBody>{filtered.map(row => <TableRow key={row.id}>
            <TableCell><Link className="text-primary underline" to={'/invoices/'+row.id}>{row.name}</Link></TableCell>
            <TableCell>{relation(row,'client_id','/clients','clients.view')}</TableCell><TableCell>{relation(row,'deal_id','/deals','deals.view')}</TableCell><TableCell>{relation(row,'exhibition_id','/expos','exhibitions.view')}</TableCell>
            <TableCell className="whitespace-nowrap">{moneyLabel(row.amount,row.currency)}</TableCell><TableCell>{row.currency}</TableCell><TableCell className="whitespace-nowrap">{row.due_date}</TableCell>
            <TableCell className="whitespace-nowrap">{moneyLabel(row.paid_amount,row.currency)}</TableCell><TableCell className="whitespace-nowrap">{moneyLabel(row.remaining_amount,row.currency)}</TableCell><TableCell><Badge variant="outline">{row.status==='paid'?'Paid':'Outstanding'}</Badge></TableCell>
          </TableRow>)}</TableBody></Table></div>}
      </CardContent></Card><p className="text-sm text-muted-foreground">Showing {filtered.length} of {rows.length} authorized invoices. Filters apply across all loaded records.</p>
    </>)}
    <Dialog open={open} onOpenChange={value => {if(!saving) setOpen(value);}}><DialogContent className="max-h-[90vh] overflow-y-auto"><DialogHeader><DialogTitle>Create invoice</DialogTitle><DialogDescription>Use an existing authorized deal. Its amount and currency remain authoritative.</DialogDescription></DialogHeader>
      <form className="space-y-4" onSubmit={create}>
        {saveError && <p role="alert" className="text-destructive">{saveError}</p>}
        <div><Label htmlFor="invoice-reference">Invoice reference</Label><Input id="invoice-reference" required maxLength={255} value={form.name} onChange={e => setForm({...form,name:e.target.value})}/></div>
        <label className="block space-y-2">Deal<select aria-label="Invoice deal" required className="w-full rounded-md border bg-background h-10 px-3" value={form.deal_id} onChange={e => setForm({...form,deal_id:e.target.value})}><option value="">Select a deal</option>{deals.map(deal => <option key={deal.id} value={deal.id}>{deal.name} — {moneyLabel(deal.amount,deal.currency)}</option>)}</select></label>
        {selectedDeal && <p className="text-sm text-muted-foreground">Deal amount: {moneyLabel(selectedDeal.amount,selectedDeal.currency)}</p>}
        <div><Label htmlFor="invoice-due">Due date</Label><Input id="invoice-due" type="date" required value={form.due_date} onChange={e => setForm({...form,due_date:e.target.value})}/></div>
        <div><Label htmlFor="invoice-notes">Notes</Label><Textarea id="invoice-notes" value={form.notes} onChange={e => setForm({...form,notes:e.target.value})}/></div>
        <div className="flex gap-2"><Button disabled={saving || !form.deal_id}>{saving?'Creating…':'Create invoice'}</Button><Button type="button" variant="outline" disabled={saving} onClick={() => setOpen(false)}>Cancel</Button></div>
      </form>
    </DialogContent></Dialog>
  </div>;
}
