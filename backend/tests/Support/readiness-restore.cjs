const fs=require('fs'),path=require('path'),cp=require('child_process'),crypto=require('crypto'),zlib=require('zlib'),assert=require('assert/strict');
module.exports=function(input){
 const tools=input.tools,config=JSON.parse(fs.readFileSync(tools.restoreCredentials));
 const bin=tools.mysqlBin,base=path.join(tools.output,'restore-'+Date.now());fs.mkdirSync(base,{recursive:true});
 const env={...process.env,MYSQL_PWD:config.root};const args=['--no-defaults','--protocol=TCP','--host=127.0.0.1','--port=33198','--user=root','--default-character-set=utf8mb4'];
 const query=sql=>cp.execFileSync(path.join(bin,'mysql.exe'),[...args,'--batch','--raw','--skip-column-names','-e',sql],{env,encoding:'utf8',timeout:30000,windowsHide:true}).trim();
 assert.equal(query('SELECT @@port'),'33198');
 const dump=db=>cp.execFileSync(path.join(bin,'mysqldump.exe'),[...args,'--single-transaction','--skip-comments','--no-tablespaces','--set-gtid-purged=OFF','--hex-blob','--order-by-primary','--skip-add-locks',db],{env,timeout:30000,maxBuffer:64*1024*1024,windowsHide:true});
 const suffix=Date.now().toString(36),targets={};const hashes={};
 const key=crypto.randomBytes(32);fs.writeFileSync(path.join(base,'private-backup-key'),key,{mode:0o600});
 for(const source of ['space_crm_test','green_life_expo_test']){
  assert.equal(query('SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME="'+source+'"'),source);
  let raw;if(tools.recoveryArchive){const saved=fs.readFileSync(path.join(tools.recoveryArchive,source+'.enc')),oldKey=fs.readFileSync(path.join(tools.recoveryArchive,'private-backup-key')),open=crypto.createDecipheriv('aes-256-gcm',oldKey,saved.subarray(0,12));open.setAuthTag(saved.subarray(12,28));raw=zlib.gunzipSync(Buffer.concat([open.update(saved.subarray(28)),open.final()]));}else{raw=dump(source);}const iv=crypto.randomBytes(12),cipher=crypto.createCipheriv('aes-256-gcm',key,iv);const sealed=Buffer.concat([cipher.update(zlib.gzipSync(raw)),cipher.final()]);
  fs.writeFileSync(path.join(base,source+'.enc'),Buffer.concat([iv,cipher.getAuthTag(),sealed]));
  const encrypted=fs.readFileSync(path.join(base,source+'.enc')),decipher=crypto.createDecipheriv('aes-256-gcm',key,encrypted.subarray(0,12));decipher.setAuthTag(encrypted.subarray(12,28));const recovered=zlib.gunzipSync(Buffer.concat([decipher.update(encrypted.subarray(28)),decipher.final()]));assert.deepEqual(raw,recovered);
  const target=(source==='space_crm_test'?'space_p13_restore_':'greenlife_p13_restore_')+suffix;const settings=JSON.parse(query('SELECT JSON_OBJECT("charset",DEFAULT_CHARACTER_SET_NAME,"collation",DEFAULT_COLLATION_NAME) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME="'+source+'"'));assert.match(settings.charset,/^[a-z0-9_]+$/);assert.match(settings.collation,/^[a-z0-9_]+$/);query('CREATE DATABASE `'+target+'` CHARACTER SET '+settings.charset+' COLLATE '+settings.collation);
  cp.execFileSync(path.join(bin,'mysql.exe'),[...args,target],{env,input:recovered,timeout:30000,maxBuffer:1024*1024,windowsHide:true});
  const canonical=buffer=>buffer.toString('utf8').replace(/CHARACTER SET utf8mb4 COLLATE (utf8mb4_[a-zA-Z0-9_]+)/g,'COLLATE $1');const hash=buffer=>crypto.createHash('sha256').update(canonical(buffer)).digest('hex');assert.equal(hash(dump(target)),hash(raw),'Restored schema and inserts must match (only redundant explicit utf8mb4 column charset is normalized).');targets[source]=target;hashes[source]=hash(raw);
 }
 let foreignKeysChecked=0;const ident=name=>{assert.match(name,/^[a-zA-Z0-9_]+$/);return '\x60'+name+'\x60';};
 for(const database of Object.values(targets)){
  const keys=query('SELECT JSON_OBJECT("table",TABLE_NAME,"constraint",CONSTRAINT_NAME,"column",COLUMN_NAME,"parent",REFERENCED_TABLE_NAME,"parentColumn",REFERENCED_COLUMN_NAME) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA="'+database+'" AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY TABLE_NAME,CONSTRAINT_NAME,ORDINAL_POSITION').split('\n').filter(Boolean).map(JSON.parse);const groups=new Map();for(const key of keys){const name=key.table+'.'+key.constraint;if(!groups.has(name))groups.set(name,[]);groups.get(name).push(key);}const checks=[];
  for(const columns of groups.values()){const first=columns[0],join=columns.map(x=>'c.'+ident(x.column)+'=p.'+ident(x.parentColumn)).join(' AND '),nonNull=columns.map(x=>'c.'+ident(x.column)+' IS NOT NULL').join(' AND ');checks.push('SELECT COUNT(*) n FROM '+ident(database)+'.'+ident(first.table)+' c LEFT JOIN '+ident(database)+'.'+ident(first.parent)+' p ON '+join+' WHERE '+nonNull+' AND p.'+ident(first.parentColumn)+' IS NULL');foreignKeysChecked++;}
  for(let i=0;i<checks.length;i+=15)assert.equal(query('SELECT SUM(n) FROM ('+checks.slice(i,i+15).join(' UNION ALL ')+') orphan_checks'),'0');
 }
 const erp=targets.space_crm_test,web=targets.green_life_expo_test;
 const rows=query('SELECT JSON_OBJECT("media",s.media_id,"sha",s.sha256,"scan",s.scan_reference,"identity",s.identity_id,"membership",s.membership_id,"participant",s.participant_id,"event",s.exhibition_id,"requirement",r.requirement_id,"version",s.result_version) FROM `'+erp+'`.readiness_document_submissions s JOIN `'+erp+'`.readiness_results r ON r.id=s.result_id').split('\n').filter(Boolean).map(JSON.parse);assert.ok(rows.length>=2);
 for(const row of rows){
  const file=JSON.parse(query('SELECT JSON_OBJECT("path",path,"context",readiness_context,"sha",sha256) FROM `'+web+'`.portal_media WHERE id="'+row.media+'"'));assert.equal(file.sha,row.sha);
  const original=path.resolve(input.website,'storage/app/participant-private',file.path),root=path.resolve(input.website,'storage/app/participant-private');assert.ok(original.startsWith(root+path.sep));const bytes=fs.readFileSync(original);assert.equal(crypto.createHash('sha256').update(bytes).digest('hex'),row.sha);
  const dest=path.join(base,'private-files',row.media+'.pdf');fs.mkdirSync(path.dirname(dest),{recursive:true});fs.copyFileSync(original,dest);assert.deepEqual(fs.readFileSync(dest),bytes);
  const code=String.raw`require $argv[1];$key=getenv('P13_TEST_RESTORE_APP_KEY');$e=new Illuminate\Encryption\Encrypter(base64_decode(substr($key,7)),'AES-256-CBC');echo $e->decryptString(stream_get_contents(STDIN));`;
  const scope=JSON.parse(cp.execFileSync(input.php,['-r',code,path.join(input.website,'vendor/autoload.php')],{env:{...process.env,P13_TEST_RESTORE_APP_KEY:input.websiteEnvironment.APP_KEY},input:file.context,encoding:'utf8',timeout:10000,windowsHide:true}));assert.equal(scope.identity_id,row.identity);assert.equal(scope.membership_id,row.membership);assert.equal(scope.requirement_id,row.requirement);assert.equal(scope.result_version,row.version-1);
  assert.equal(query('SELECT COUNT(*) FROM `'+web+'`.portal_scan_events WHERE file_id="'+row.media+'" AND claim_id="'+row.scan+'" AND outcome="clean"'),'1');
 }
 const result={status:'PASS',targets,encryptedDatabaseRoundTrip:true,foreignKeysChecked,orphans:0,canonicalSchemaAndInsertHashes:hashes,privateFilesAndDecryptableContext:rows.length,operationalDatabasesTouched:false};fs.writeFileSync(path.join(tools.output,'restore-results.json'),JSON.stringify(result,null,2));return result;
};
