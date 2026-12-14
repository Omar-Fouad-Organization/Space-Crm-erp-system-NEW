import { useEffect, useState } from 'react';
import { Choices, useOptions } from '@/components/RecordSelect';
import { api } from '@/crm/api';

type Participant = {id:number; kind:string; standard_eligible:boolean; profile_version:number; profile:{name_en?:string; name_ar?:string}};
type Match = {id:number; buyer_id:number; exhibitor_id:number; status:string};
type Rep = {id:number; person_id:number; name:string; active:boolean};

export function useParticipants(event:string|number) {
  const {rows,...state} = useOptions<Participant>(event ? 'b2b?section=profiles&exhibition_id='+encodeURIComponent(event) : '');
  return {...state, options:rows.map(p=>({
    id:p.id, name:(p.profile.name_en || p.profile.name_ar || 'Participant')+' · '+p.kind,
    kind:p.kind, eligible:p.standard_eligible, version:p.profile_version
  }))};
}

export function useIntroductions(event:string, selected:string, visible:boolean) {
  const participants=useParticipants(visible ? event : '');
  const matches=useOptions<Match>(visible ? 'b2b?section=matches&exhibition_id='+encodeURIComponent(event) : '');
  const names=new Map(participants.options.map(p=>[Number(p.id),p.name]));
  const eligible=matches.rows.filter(m=>m.status==='mutually_accepted' && names.has(Number(m.buyer_id)) && names.has(Number(m.exhibitor_id)));
  return {
    match:eligible.find(m=>String(m.id)===selected),
    props:{
      options:eligible.map(m=>({id:m.id,name:names.get(Number(m.buyer_id))+' → '+names.get(Number(m.exhibitor_id))})),
      loading:participants.loading || matches.loading,
      error:participants.error || matches.error,
      retry:participants.error ? participants.retry : matches.retry
    }
  };
}

export function Representative({participant,person=false,id,value,onChange,required}:{
  participant?:number; person?:boolean; id:string; value:string; onChange:(value:string)=>void; required:boolean;
}) {
  const [result,setResult]=useState<{participant:number; rows:Rep[]; error?:boolean}>();
  const [attempt,retry]=useState(0);
  useEffect(()=>{
    let live=true;
    setResult(undefined);
    if(participant) api<{representatives:Rep[]}>('b2b/participants/'+participant)
      .then(data=>{if(live)setResult({participant,rows:data.representatives});})
      .catch(()=>{if(live)setResult({participant,rows:[],error:true});});
    return ()=>{live=false;};
  },[participant,attempt]);
  const current=result?.participant===participant ? result : undefined;
  return <Choices id={id} required={required} placeholder={person?'Choose existing person':'Choose representative'}
    disabled={!participant && !value} loading={!!participant&&!current} error={current?.error} retry={()=>retry(n=>n+1)}
    value={value} onChange={e=>onChange(e.target.value)}
    options={person && value && !participant ? [{id:value,name:"Keep current person"}] : (current?.rows||[]).filter(r=>r.active).map(r=>({id:person?r.person_id:r.id,name:r.name}))}/>;
}
