type Proof={audit:{id:number};approval:{id:number};before:Record<string,string|number>;after:Record<string,string|number>};
export default function OpeningAmendmentEvidence({proof,rtl}:{proof?:Proof;rtl:boolean}){
 if(!proof)return null;const t=(en:string,ar:string)=>rtl?ar:en;
 const labels:Record<string,string>={amount:t('Contract gross EGP','إجمالي العقد بالجنيه'),base_price:t('Base price EGP','السعر الأساسي بالجنيه'),discount_percentage:t('Discount %','الخصم ٪'),tax_percentage:t('VAT %','الضريبة ٪'),commission_percentage:t('Commission rate %','نسبة العمولة ٪')};
 return <div className="space-y-2 rounded-md border p-4"><p className="font-medium">{t('Original approved contract amendment','تعديل العقد الأصلي المعتمد')}</p><p className="text-sm text-muted-foreground">{t('Contract / approval audits','سجلا العقد والاعتماد')}: #{proof.audit.id} / #{proof.approval.id}</p>{Object.keys(proof.before).map(k=><p key={k} className="break-words text-sm">{labels[k]||k}: <bdi dir="ltr">{String(proof.before[k])} → {String(proof.after[k])}</bdi></p>)}</div>;
}
