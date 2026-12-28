import base64,json,sys,urllib.request,urllib.error,uuid
B='http://localhost:8205/ocs/v2.php/apps/tables/api/2'
PW='extremelySafePassword123'
def call(user,method,path,body=None):
    req=urllib.request.Request(B+path+('&' if '?' in path else '?')+'format=json',method=method,data=json.dumps(body).encode() if body is not None else None)
    req.add_header('Authorization','Basic '+base64.b64encode(f'{user}:{PW}'.encode()).decode())
    req.add_header('OCS-APIRequest','true'); req.add_header('Content-Type','application/json'); req.add_header('Accept','application/json')
    try:
        with urllib.request.urlopen(req) as r: return r.status,json.load(r)['ocs']['data']
    except urllib.error.HTTPError as e:
        t=e.read().decode()
        try: return e.code,json.loads(t)['ocs']['data']
        except Exception: return e.code,t[:200]
def table(user,title):
    s,d=call(user,'POST','/tables',{'title':title,'template':'custom','emoji':'x'}); assert s==200,(s,d); return d
def app(user,name,nodes=[]):
    s,d=call(user,'POST','/contexts',{'name':name,'iconName':'star','description':'','nodes':nodes}); assert s==200,(s,d); return d
tag=uuid.uuid4().hex[:6]
if sys.argv[1]=='3202':
    bobs=table('bob','bobs '+tag); mine=app('carol','mine '+tag)
    empty={'addTables':[],'modifyTables':[]}
    imp=lambda nodes,tables=empty: call('carol','POST',f"/contexts/{mine['id']}/scheme/import",{'name':'mine','iconName':'star','description':'','nodes':nodes,'tables':tables})
    mod=lambda u:{'addTables':[],'modifyTables':[{'uuid':u,'title':'T','emoji':'x','description':'','columns':[],'views':[],'columnOrder':[],'sort':[]}]}
    node=lambda u:[{'node_type':0,'node_uuid':u,'permissions':1}]
    unk=str(uuid.uuid4())
    def show(l,r):
        d=r[1]; print(l,r[0],(d.get('message') if isinstance(d,dict) and 'message' in d else ('nodes=%d'%len(d.get('nodes') or {}) if isinstance(d,dict) else d)))
    show('node unknown',imp(node(unk)))
    show('node bobs',imp(node(bobs['uuid'])))
    show('modify unknown',imp([],mod(unk)))
    show('modify bobs',imp([],mod(bobs['uuid'])))
if sys.argv[1]=='3201':
    t1=table('carol','src table '+tag); t2=table('carol','other '+tag)
    src=app('carol','src '+tag,[{'id':t1['id'],'type':0,'permissions':1}])
    rel=list(call('carol','GET',f"/contexts/{src['id']}")[1]['nodes'].keys() if isinstance(call('carol','GET',f"/contexts/{src['id']}")[1]['nodes'],dict) else [n['id'] for n in call('carol','GET',f"/contexts/{src['id']}")[1]['nodes']])[0]
    s,p=call('carol','POST',f"/contexts/{src['id']}/pages",{'title':'Overview'}); print('create page',s,str(p)[:160])
    s,w=call('carol','PATCH',f"/contexts/{src['id']}/pages/{p['id']}",{'widgets':[{'type':'data','title':'W','gridX':0,'gridY':0,'gridWidth':12,'gridHeight':5,'settings':{},'source':{'nodeRelId':int(rel)}}]}); print('widgets',s,str(w)[:200])
    s,m=call('carol','POST','/menu',{'context':src['id'],'title':'Over','target':{'pageId':p['id']}}); print('menu',s,str(m)[:160])
    s,sch=call('carol','GET',f"/contexts/{src['id']}/scheme/export"); print('export',s,[(x['title'],x['technical_name'],[ (y['type'],(y.get('source') or {}).get('targetType')) for y in x.get('widgets',[])]) for x in sch['pages'].values()],sch['menu'])
    pg=[x for x in sch['pages'].values() if x['title']=='Overview'][0]
    pg['widgets'].append({'type':'data','title':'Elsewhere','gridX':0,'gridY':5,'gridWidth':12,'gridHeight':5,'settings':{},'source':{'targetType':'table','targetUuid':t2['uuid']}})
    tgt=app('carol','tgt '+tag)
    sch['tables']=[]
    s,pv=call('carol','POST',f"/contexts/{tgt['id']}/scheme/preview-changes",{'updateScheme':sch}); print('preview',s, pv if s!=200 else '', pv['pages']['skipped'] if s==200 else pv, [i['displayTitle'] for i in pv['menu']['to']] if s==200 else '', pv['menu']['skipped'] if s==200 else '')
    s,im=call('carol','POST',f"/contexts/{tgt['id']}/scheme/import",{'name':'tgt','iconName':'star','description':'','nodes':sch['nodes'],'tables':{'addTables':[],'modifyTables':[]},'menu':pv['menu']['to'],'pages':pv['pages']['to']}); print('import',s,str(im)[:120] if s!=200 else '')
    s,after=call('carol','GET',f"/contexts/{tgt['id']}/scheme/export")
    print('after pages',[(x['title'],x['technical_name'],[(y['title'],(y.get('source') or {}).get('targetUuid')==t1['uuid']) for y in x.get('widgets',[])]) for x in after['pages'].values()])
    print('after nodes',[n['node_uuid']==t1['uuid'] for n in after['nodes']]); print('after menu',[(i['displayTitle'],i['target']) for i in after['menu']])
