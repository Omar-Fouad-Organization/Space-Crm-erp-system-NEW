import {RecordSelect} from '@/components/RecordSelect';
import {useEffect,useRef,useState} from 'react';
import jsQR from 'jsqr';
import {api,label} from '@/crm/api';
import {useAuth} from '@/contexts/AuthContext';
import {Button} from '@/components/ui/button';
import {Input} from '@/components/ui/input';
import {Label} from '@/components/ui/label';
import {Textarea} from '@/components/ui/textarea';
import {Card,CardHeader,CardTitle,CardDescription,CardContent} from '@/components/ui/card';

type GateResult={result:string;admitted:boolean;replayed:boolean;entry_sequence:number|null;verified_at:string|null};
type Policy={enabled:boolean;delivery_enabled:boolean;allow_reentry:boolean};
export default function VisitorGatePanel(){
 const {can}=useAuth(),[event,setEvent]=useState(''),[available,setAvailable]=useState(false),[policy,setPolicy]=useState<Policy>({enabled:false,delivery_enabled:false,allow_reentry:false});
 const [credential,setCredential]=useState(''),[busy,setBusy]=useState(false),[message,setMessage]=useState(''),[result,setResult]=useState<GateResult|null>(null),[camera,setCamera]=useState(false);
 const [reason,setReason]=useState(''),[reentry,setReentry]=useState(false),[email,setEmail]=useState(''),[matches,setMatches]=useState<{id:number;name:string;visitor_visit_date:string;status:string}[]>([]);
 const video=useRef<HTMLVideoElement>(null),stream=useRef<MediaStream|null>(null),frame=useRef<number>(0),scanning=useRef(false),device=useRef(crypto.randomUUID());
 const pending=useRef<{request_id:string;credential:string}|null>(null);
 const outcome=useRef<HTMLDivElement>(null);
 useEffect(()=>{if(result||message)outcome.current?.scrollIntoView({block:'center',behavior:'smooth'});},[result,message]);
 const stop=()=>{scanning.current=false;cancelAnimationFrame(frame.current);stream.current?.getTracks().forEach(t=>t.stop());stream.current=null;setCamera(false);};
 useEffect(()=>{const hide=()=>{if(document.hidden)stop();};document.addEventListener('visibilitychange',hide);return()=>{stop();document.removeEventListener('visibilitychange',hide);};},[]);
 useEffect(()=>{stop();setAvailable(false);setResult(null);pending.current=null;setCredential('');if(!event)return;let live=true;api<{available:boolean;policy:Policy}>(`intake/gate?exhibition_id=${encodeURIComponent(event)}`).then(r=>{if(live){setAvailable(r.available);setPolicy(r.policy);setMessage('');}}).catch(e=>{if(live)setMessage(e.message);});return()=>{live=false;};},[event]);
 const submit=async(token=credential,manualId?:number)=>{
  stop();setResult(null);setMessage('');if(!navigator.onLine){setMessage('Online verification unavailable. Do not admit. Reconnect and retry.');return;}
  if(!available||!policy.enabled){setMessage('Gate admission is inactive. Do not admit.');return;}
  if(busy)return;setBusy(true);
  if(!manualId&&pending.current?.credential!==token)pending.current={request_id:crypto.randomUUID(),credential:token};
  const payload={request_id:manualId?crypto.randomUUID():pending.current!.request_id,exhibition_id:Number(event),device_reference:device.current,reentry,reason:reason||undefined,...(manualId?{submission_id:manualId}:{credential:token})};
  try{const r=await api<GateResult>('intake/gate/'+(manualId?'manual':'scan'),'POST',payload);setResult(r);pending.current=null;setCredential('');}
  catch(e){setMessage('Not admitted: '+(e as Error).message+' If the network failed, retry the same scan; never approve offline.');}
  finally{setBusy(false);}
 };
 const start=async()=>{
  stop();setResult(null);setMessage('');
  if(!window.isSecureContext||!navigator.mediaDevices?.getUserMedia){setMessage('Camera requires HTTPS and a supported browser. Use an approved QR reader or audited manual lookup.');return;}
  try{stream.current=await navigator.mediaDevices.getUserMedia({video:{facingMode:{ideal:'environment'}},audio:false});setCamera(true);scanning.current=true;
   await new Promise<void>(resolve=>requestAnimationFrame(()=>resolve()));const element=video.current;if(!element){stop();return;}element.srcObject=stream.current;await element.play();
   const canvas=document.createElement('canvas'),ctx=canvas.getContext('2d',{willReadFrequently:true});if(!ctx)throw Error('Camera decoder unavailable');
   let last=0;const tick=(at:number)=>{if(!scanning.current)return;if(at-last>180&&element.readyState>=2){last=at;const scale=Math.min(1,720/element.videoWidth);canvas.width=Math.round(element.videoWidth*scale);canvas.height=Math.round(element.videoHeight*scale);if(canvas.width&&canvas.height){ctx.drawImage(element,0,0,canvas.width,canvas.height);const pixels=ctx.getImageData(0,0,canvas.width,canvas.height),code=jsQR(pixels.data,pixels.width,pixels.height,{inversionAttempts:'dontInvert'});if(code){stop();setCredential(code.data);void submit(code.data);return;}}}frame.current=requestAnimationFrame(tick);};frame.current=requestAnimationFrame(tick);
  }catch(e){stop();setMessage((e as Error).name==='NotAllowedError'?'Camera permission denied. Enable permission or use an approved reader / audited manual lookup.':'Camera unavailable. No admission has been recorded.');}
 };
 const lookup=async()=>{setBusy(true);setMessage('');try{const r=await api<{data:typeof matches}>('intake/gate/lookup','POST',{exhibition_id:Number(event),email,reason});setMatches(r.data);}catch(e){setMessage((e as Error).message);}finally{setBusy(false);}};
 const savePolicy=async()=>{setBusy(true);try{await api('intake/gate/policy','PUT',{exhibition_id:Number(event),...policy,reason});setMessage('Event policy recorded. Global feature and verified-mail gates still apply.');}catch(e){setMessage((e as Error).message);}finally{setBusy(false);}};
 const change=async(id:number,action:string)=>{setBusy(true);try{await api(`intake/tickets/${id}`,'POST',{action,reason});setMessage('Ticket '+action+' recorded; old credentials cannot be used.');}catch(e){setMessage((e as Error).message);}finally{setBusy(false);}};
 return <Card className="crm-card"><CardHeader><CardTitle>Visitor tickets &amp; gate</CardTitle><CardDescription>Green Life first-party admission. Registration is not attendance. Online verification is mandatory; a copied QR can be presented by someone else unless staff verify identity.</CardDescription></CardHeader><CardContent className="space-y-5">
  <div className="max-w-sm space-y-2"><Label htmlFor="gate-event">Gate exhibition</Label><RecordSelect resource="exhibitions" placeholder="Choose exhibition" id="gate-event" value={event} onChange={e=>setEvent(e.target.value)}/></div>
  <p role="status">{available&&policy.enabled?'Online gate verification available':'Admission inactive / unavailable — do not admit'}</p>
  <div ref={outcome} aria-live="polite">{result&&<div role="status" className={'rounded-md border p-4 '+(result.admitted&&!result.replayed?'border-green-300 bg-green-50 text-green-900':result.result==='already_entered'||result.replayed?'border-amber-300 bg-amber-50 text-amber-950':'border-red-300 bg-red-50 text-red-900')}><strong>{result.replayed?'Previously processed command — do not admit twice':result.admitted?'ACCEPTED — verified online':label(result.result)+' — no new admission'}</strong>{result.verified_at&&<p>Verified entry: {new Date(result.verified_at).toLocaleString()} · entry {result.entry_sequence}</p>}</div>}{message&&<p role="alert" className="text-crm-secondary-text">{message}</p>}</div>
  {can('visitors.gate.scan')&&<div className="space-y-4"><div className="flex flex-wrap gap-3"><Button disabled={busy||!available||!policy.enabled} onClick={start}>Start camera</Button><Button variant="outline" disabled={!camera} onClick={stop}>Stop camera</Button></div>
   <video ref={video} muted playsInline aria-label="Gate QR camera" className={camera?'w-full max-w-lg rounded-md':'hidden'}/>
   <Label htmlFor="gate-token">QR credential from an approved reader</Label><Input id="gate-token" type="password" autoComplete="off" value={credential} onChange={e=>{setCredential(e.target.value);pending.current=null;}} maxLength={128}/>
   <Button disabled={busy||!credential||!available||!policy.enabled} onClick={()=>submit()}>Verify admission online</Button>
   {can('visitors.gate.reenter')&&<Label className="flex gap-2 items-center"><input type="checkbox" checked={reentry} onChange={e=>{setReentry(e.target.checked);pending.current=null;}}/>Request explicitly authorized re-entry (event policy and reason required)</Label>}
  </div>}
  <div className="space-y-2"><Label htmlFor="gate-reason">Audit reason for manual lookup, re-entry or policy change</Label><Textarea id="gate-reason" value={reason} onChange={e=>{setReason(e.target.value);pending.current=null;}} maxLength={1000}/></div>
  {can('visitors.gate.manual')&&<div className="space-y-3 border-t pt-4"><h3 className="font-medium">Audited manual exception</h3><p>Verify the visitor's identity under organizer policy. This does not bypass cancellation, revocation, dates or duplicate checks.</p><Label htmlFor="gate-email">Exact registered email</Label><Input id="gate-email" type="email" value={email} onChange={e=>setEmail(e.target.value)}/><Button variant="outline" disabled={busy||!event||reason.length<10||!email} onClick={lookup}>Look up permitted visitor</Button>
   {matches.map(v=><div className="flex flex-wrap items-center gap-3 rounded border p-3" key={v.id}><span>{v.name} · {v.visitor_visit_date} · {label(v.status)}</span><Button disabled={busy||!available||reason.length<10} onClick={()=>submit('',v.id)}>Record manual exception</Button>{can('visitors.tickets.manage')&&<><Button variant="outline" disabled={busy||reason.length<10} onClick={()=>change(v.id,'revoke')}>Revoke ticket</Button><Button variant="outline" disabled={busy||reason.length<10} onClick={()=>change(v.id,'rotate')}>Replace ticket</Button></>}</div>)}
  </div>}
  {can('visitors.tickets.manage')&&<div className="space-y-3 border-t pt-4"><h3 className="font-medium">Organizer event approval</h3>{(['enabled','delivery_enabled','allow_reentry'] as const).map(k=><Label key={k} className="flex gap-2 items-center"><input type="checkbox" checked={policy[k]} onChange={e=>setPolicy(p=>({...p,[k]:e.target.checked}))}/>{label(k)}</Label>)}<Button variant="outline" disabled={busy||!event||reason.length<10} onClick={savePolicy}>Save reviewed event policy</Button></div>}
 </CardContent></Card>;
}
