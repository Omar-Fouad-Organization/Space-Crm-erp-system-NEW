// Optional synthetic-only browser acceptance. No operational credentials or provider requests.
const fs=require('node:fs'),path=require('node:path'),http=require('node:http'),assert=require('node:assert/strict');
(async()=>{
 const input=JSON.parse(fs.readFileSync(0,'utf8')),tools=input.tools,{chromium}=require(tools.module),errors=[],checks=[];
 const proxy=http.createServer((request,response)=>{
  const url=new URL(request.url,'http://127.0.0.1');
  if(url.pathname.startsWith('/ERP/api/')||url.pathname.startsWith('/api/')){
   const origin=new URL(input.erp),forward=http.request({hostname:origin.hostname,port:origin.port,path:url.pathname.startsWith('/ERP/')?request.url.slice(4):request.url,method:request.method,headers:{...request.headers,host:origin.host}},upstream=>{response.writeHead(upstream.statusCode,upstream.headers);upstream.pipe(response);});
   forward.on('error',()=>{response.writeHead(502);response.end();});request.pipe(forward);return;
  }
  const root=path.resolve(tools.erpDist),file=path.resolve(root,url.pathname.replace(/^\/ERP\//,'')||'index.html');
  if(!file.startsWith(root+path.sep)){response.writeHead(403);response.end();return;}
  const target=fs.existsSync(file)&&fs.statSync(file).isFile()?file:path.join(root,'index.html');
  response.writeHead(200,{'Content-Type':({'.html':'text/html','.js':'text/javascript','.css':'text/css','.svg':'image/svg+xml','.png':'image/png'})[path.extname(target)]||'application/octet-stream','Cache-Control':'no-store'});fs.createReadStream(target).pipe(response);
 });
 await new Promise(resolve=>proxy.listen(0,'127.0.0.1',resolve));
 const base='http://127.0.0.1:'+proxy.address().port,browser=await chromium.launch({executablePath:tools.browser,headless:true});
 try{
  const context=await browser.newContext({viewport:{width:1440,height:1000}}),page=await context.newPage();page.on('pageerror',e=>errors.push(e.message));
  await page.goto(base+'/ERP/#/login');await page.getByRole('button',{name:'Enter CRM System',exact:true}).click();await page.getByLabel('Email',{exact:true}).fill(input.email);await page.getByLabel('Password',{exact:true}).fill(input.password);await page.getByRole('button',{name:'Sign in',exact:true}).click();await page.waitForURL('**/#/dashboard');checks.push('Normal staff login and existing dashboard');
  await page.goto(base+'/ERP/#/visitors');await page.getByRole('heading',{name:'Visitor Management',exact:true}).waitFor();await page.getByText('Registration counts are not physical attendance.',{exact:true}).waitFor();checks.push('Original visitor workspace preserved');
  await page.getByRole('tab',{name:'Attendance',exact:true}).click();await page.getByLabel('Exhibition ID',{exact:true}).fill(String(input.event));await page.getByText('Verified check-in data unavailable.',{exact:true}).waitFor();await page.getByRole('cell',{name:'Unverified legacy date',exact:true}).count();
  await page.getByRole('cell',{name:'زائر تجريبي Synthetic visitor',exact:true}).waitFor();assert.equal(await page.getByLabel('Verified entry',{exact:true}).isEnabled(),false);checks.push('Real scoped API: registration present, verified metrics unavailable, check-in filter disabled');
  await page.getByRole('button',{name:/^View #/}).click();await page.getByText('No accepted evidence. Attendance is not inferred.',{exact:true}).waitFor();await page.getByRole('button',{name:'Close',exact:true}).click();checks.push('Read-only evidence dialog does not invent presence');
  await page.getByRole('button',{name:'Review exceptions',exact:true}).click();await page.getByRole('heading',{name:'Source exceptions',exact:true}).waitFor();checks.push('Restricted exception read uses staff session');
  const exported=page.waitForResponse(r=>new URL(r.url()).pathname==='/ERP/api/intake/attendance/export'&&r.request().method()==='POST');await page.getByRole('button',{name:'Export attendance',exact:true}).click();const csv=await exported;assert.equal(csv.status(),200);assert.match(csv.headers()['content-disposition'],/visitor-attendance\.csv/);assert.match(await csv.text(),/unavailable/);checks.push('Scoped report export returned CSV via /ERP/ API; native download event is not asserted');
  await page.setViewportSize({width:390,height:844});assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),true);checks.push('Mobile page has no horizontal document overflow');
  fs.mkdirSync(tools.output,{recursive:true});await page.screenshot({path:path.join(tools.output,'visitor-attendance-mobile.png')});
  assert.deepEqual(errors,[]);fs.writeFileSync(path.join(tools.output,'results.json'),JSON.stringify({status:'PASS',synthetic:true,checks},null,2));console.log(JSON.stringify({status:'PASS',checks}));
 }finally{await browser.close();proxy.closeAllConnections();await new Promise(resolve=>proxy.close(resolve));}
})().catch(e=>{console.error(String(e.message).split('Call log:')[0]);process.exitCode=1;});
