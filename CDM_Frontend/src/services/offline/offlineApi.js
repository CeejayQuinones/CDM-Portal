import { offlineDb } from './offlineDb.js'
import { currentOfflineUser, loginOffline } from './offlineAuth.js'
import { ensureOfflineSeeded } from './offlineSeeder.js'
import { performanceMonitor } from '../performance/performanceMonitor.js'
const wrap = (data, status=200) => ({ data:{ data }, status, headers:{}, config:{} })
const fail = (message, status=422) => { throw Object.assign(new Error(message), { response:{ status, data:{ message } }, config:{} }) }
const today = () => new Date().toISOString().slice(0,10)
const paginator = (data) => ({ data, current_page:1, last_page:1, per_page:data.length || 15, total:data.length })
const paged = (rows, page, size) => { const current=Math.max(1,Number(page)||1);return {data:rows.slice((current-1)*size,current*size),current_page:current,last_page:Math.max(1,Math.ceil(rows.length/size)),per_page:size,total:rows.length} }
async function hydrate(studentId = null) {
  const [requests, appointments, types, students] = await Promise.all([
    studentId ? offlineDb.allByIndex('document_requests', 'student_id', studentId) : offlineDb.all('document_requests'),
    studentId ? offlineDb.allByIndex('appointments', 'student_id', studentId) : offlineDb.all('appointments'),
    offlineDb.all('document_types'),
    studentId ? offlineDb.get('students', studentId).then((student) => student ? [student] : []) : offlineDb.all('students'),
  ])
  const [users, records] = studentId && students[0]
    ? await Promise.all([
        offlineDb.get('users', students[0].user_id).then((user) => user ? [user] : []),
        offlineDb.allByIndex('physical_records', 'student_id', studentId),
      ])
    : await Promise.all([offlineDb.all('users'), offlineDb.all('physical_records')])
  const studentOf = (id) => { const s=students.find(x=>x.id===id), u=users.find(x=>x.id===s?.user_id), r=records.find(x=>x.student_id===id); return s && {...s,user:{...u,profile:u.profile},user_profile:u.profile,physical_record_location:r && {cabinet_slot:{slot_code:r.slot_code,cabinet:{cabinet_code:r.cabinet_code}}}} }
  const hydratedRequests = requests.map((r) => ({...r,document_type:types.find(t=>t.id===r.document_type_id),student:studentOf(r.student_id),appointments:appointments.filter(a=>a.document_request_id===r.id)}))
  const hydratedAppointments = appointments.map((a) => ({...a,student:studentOf(a.student_id),document_request:hydratedRequests.find(r=>r.id===a.document_request_id)}))
  return { requests, appointments, types, hydratedRequests, hydratedAppointments }
}
const activeStatuses = ['pending','confirmed']
const registrarWindows = ['Window 1','Window 2','Window 3','Window 4']
const windowOptionsFor = (name, configuredWindow) => {
  if(registrarWindows.includes(configuredWindow))return [configuredWindow]
  const normalized=String(name||'').toLowerCase().replace(/[^a-z0-9]+/g,' ').trim()
  if(['certified true copy','certification authentication and verification','cav','course description','general weighted average','gwa','nstp serial number','medium of instruction','transfer credentials','honorable dismissal','transcript of records','tor','units earned'].includes(normalized))return ['Window 4']
  if(['adding changing dropping form','correction of name','inc completion form','leave of absence','loa','petition of subject','returnee form','shifting of course program','scholarship','withdrawal of subjects'].includes(normalized))return ['Window 3']
  return ['Window 1','Window 2']
}
async function dispatch(method, rawUrl, body={}, config={}) {
  await ensureOfflineSeeded(); const parsed=new URL(rawUrl,'https://demo.local'); const path=parsed.pathname; const params={...Object.fromEntries(parsed.searchParams),...(config.params||{})}
  if (method==='post' && path==='/login') return wrap(await loginOffline(body))
  if (method==='post' && path==='/logout') { localStorage.removeItem('cdm_portal_auth'); return wrap({ message:'Logged out.' }) }
  const user=await currentOfflineUser()
  if (method==='get' && path==='/me') return wrap(user)
  const student=await offlineDb.firstByIndex('students','user_id',user.id)
  const registrar=user.role.role_name==='Registrar Staff'
  const data=await hydrate(registrar ? null : student?.id)
  if (method==='get' && path==='/document-types') return wrap(data.types.filter(t=>t.is_active))
  if (method==='get' && path==='/document-requests') return wrap(data.hydratedRequests.filter(r=>r.student_id===student?.id))
  if (method==='post' && path==='/document-requests') { const type=data.types.find(t=>t.id===Number(body.document_type_id)); if(!type) fail('Document type is required.'); const category=String(body.purpose_category||'').trim(),details=category==='Others'?String(body.purpose_details||'').trim():'';if(!['Scholarship','Evaluation','Others'].includes(category))fail('Select a valid reason or purpose for this request.');if(category==='Others'&&!details)fail('Please specify your purpose when Others is selected.');if(details.length>500)fail('The purpose explanation must not exceed 500 characters.');const id=await offlineDb.nextId('document_requests'); const row={id,request_reference:`REQ-${String(id).padStart(6,'0')}`,student_id:student.id,document_type_id:type.id,status:'pending',purpose:category,purpose_details:details||null,quantity:Number(body.quantity||1),total_fee:type.processing_fee*Number(body.quantity||1),created_at:new Date().toISOString()}; await offlineDb.put('document_requests',row); return wrap(row,201) }
  let match=path.match(/^\/document-requests\/(\d+)\/cancel$/)
  if(method==='patch'&&match){ const row=await offlineDb.get('document_requests',Number(match[1])); if(!row||row.student_id!==student?.id) fail('Request not found.',404); if(row.status!=='pending') fail('Only pending requests may be cancelled.'); if(!(body.reason||body.cancellation_reason)?.trim()) fail('Cancellation reason is required.'); row.status='cancelled'; row.cancellation_reason=body.reason||body.cancellation_reason; row.cancelled_at=new Date().toISOString(); await offlineDb.put('document_requests',row); for(const a of data.appointments.filter(a=>a.document_request_id===row.id&&activeStatuses.includes(a.status))){a.status='cancelled';a.cancellation_reason=row.cancellation_reason;await offlineDb.put('appointments',a)} return wrap(row) }
  if(method==='get'&&path==='/appointment-availability'){ const settings=await offlineDb.get('settings','availability'); const blocked=(await offlineDb.all('blocked_dates')).filter(b=>b.is_active!==false); return wrap({month:params.month,blocked_dates:blocked,settings}) }
  if(method==='get'&&path==='/appointment-slots'){ const slots=['09:00','10:00','11:00','13:00','14:00','15:00']; const blocked=(await offlineDb.all('blocked_dates')).some(b=>b.blocked_date===params.date&&b.is_active!==false); const day=new Date(`${params.date}T00:00:00`).getDay(), settings=await offlineDb.get('settings','availability'); const unavailableReason=blocked?'This date is blocked.':(day===0&&settings.block_sunday)||(day===6&&settings.block_saturday)?'Appointments are unavailable on weekends.':''; return wrap({date:params.date,unavailable_reason:unavailableReason,slots:slots.map(time=>{const count=data.appointments.filter(a=>a.appointment_date===params.date&&a.appointment_time.startsWith(time)&&activeStatuses.includes(a.status)).length; const unavailable=Boolean(unavailableReason)||count>=2; return {time:`${time}:00`,label:time,available:!unavailable,reason:unavailableReason?'Blocked':count>=2?'Full':null,count,capacity:2}})}) }
  match=path.match(/^\/document-requests\/(\d+)\/appointments$/)
  if(method==='post'&&match) fail('Only Registrar Staff can assign appointment dates.',403)
  match=path.match(/^\/appointments\/(\d+)\/cancel$/)
  if(method==='patch'&&match) fail('Only Registrar Staff can manage appointment dates.',403)
  if(!registrar) fail('Forbidden.',403)
  if(method==='get'&&path==='/registrar/document-requests'){let rows=data.hydratedRequests;if(params.status)rows=rows.filter(r=>r.status===params.status);if(params.document_type_id)rows=rows.filter(r=>r.document_type_id===Number(params.document_type_id));if(params.view==='work_queues')return wrap({pending:paginator(rows.filter(r=>r.status==='pending')),approved:paginator(rows.filter(r=>r.status==='approved'))});return wrap(paginator(rows))}
  const activeRequests=data.hydratedRequests.filter(r=>['pending','approved'].includes(r.status))
  const studentRows=()=>{const byStudent=new Map();for(const r of activeRequests){if(!byStudent.has(r.student_id))byStudent.set(r.student_id,{...r.student,active_requests_count:0,pending_requests_count:0,approved_requests_count:0});const row=byStudent.get(r.student_id);row.active_requests_count++;row[`${r.status}_requests_count`]++}return [...byStudent.values()].sort((a,b)=>a.id-b.id)}
  if(method==='get'&&path==='/registrar/document-request-students'){let rows=studentRows();if(params.status)rows=rows.filter(s=>activeRequests.some(r=>r.student_id===s.id&&r.status===params.status));if(params.search){const term=String(params.search).toLowerCase();rows=rows.filter(s=>[s.student_number,s.user?.profile?.first_name,s.user?.profile?.last_name,...activeRequests.filter(r=>r.student_id===s.id).map(r=>r.request_reference)].some(v=>String(v||'').toLowerCase().includes(term)))}return wrap(paged(rows,params.page,15))}
  match=path.match(/^\/registrar\/document-request-students\/(\d+)(\/same-location)?$/)
  if(method==='get'&&match){const studentId=Number(match[1]),source=studentRows().find(s=>s.id===studentId),requests=activeRequests.filter(r=>r.student_id===studentId);if(!source)fail('Student requests not found.',404);if(match[2]){const slot=source.physical_record_location?.cabinet_slot;if(!slot?.cabinet?.cabinet_code||!slot.slot_code)fail('This student has no assigned cabinet and drawer/slot.');const rows=studentRows().filter(s=>s.id!==studentId&&s.physical_record_location?.cabinet_slot?.cabinet?.cabinet_code===slot.cabinet.cabinet_code&&s.physical_record_location?.cabinet_slot?.slot_code===slot.slot_code).map(s=>({...s,retrieval_required_count:0}));return wrap({location:{cabinet:slot.cabinet.cabinet_code,drawer:slot.slot_code},students:paged(rows,params.page,10)})}return wrap({student:source,requests:paged(requests.sort((a,b)=>b.id-a.id),params.page,20),retrieval_task:null,retrieval_request_ids:[]})}
  if(method==='get'&&path==='/registrar/physical-retrieval')return wrap(paged([],params.page,20))
  if(method==='get'&&path==='/registrar/document-requests/history'){
    let requestRows=data.hydratedRequests.filter(r=>['completed','rejected','cancelled'].includes(r.status))
    let appointmentRows=data.hydratedAppointments.filter(a=>['completed','cancelled','no_show'].includes(a.status))
    if(params.request_status)requestRows=requestRows.filter(r=>r.status===params.request_status)
    if(params.appointment_status)appointmentRows=appointmentRows.filter(a=>a.status===params.appointment_status)
    if(params.document_type_id){const typeId=Number(params.document_type_id);requestRows=requestRows.filter(r=>r.document_type_id===typeId);appointmentRows=appointmentRows.filter(a=>a.document_request?.document_type_id===typeId)}
    if(params.request_id){const requestId=Number(params.request_id);requestRows=requestRows.filter(r=>r.id===requestId);appointmentRows=appointmentRows.filter(a=>a.document_request_id===requestId)}
    if(params.appointment_id){const appointmentId=Number(params.appointment_id);appointmentRows=appointmentRows.filter(a=>a.id===appointmentId);const requestIds=new Set(appointmentRows.map(a=>a.document_request_id));requestRows=requestRows.filter(r=>requestIds.has(r.id))}
    if(params.search){const term=String(params.search).trim().toLowerCase();requestRows=requestRows.filter(r=>[r.request_reference,r.student?.student_number,r.document_type?.document_name,r.student?.user_profile?.first_name,r.student?.user_profile?.last_name].some(value=>String(value||'').toLowerCase().includes(term)));const requestIds=new Set(requestRows.map(r=>r.id));appointmentRows=appointmentRows.filter(a=>requestIds.has(a.document_request_id))}
    return wrap({requests:params.section==='appointments'?null:paginator(requestRows),appointments:params.section==='requests'?null:paginator(appointmentRows)})
  }
  if(method==='get'&&path==='/registrar/document-request-activity')return wrap(await offlineDb.all('activity'))
  match=path.match(/^\/registrar\/document-requests\/(\d+)$/)
  if(method==='get'&&match){const row=data.hydratedRequests.find(r=>r.id===Number(match[1]))||fail('Request not found.',404);return wrap({...row,appointment_window_options:windowOptionsFor(row.document_type?.document_name,row.document_type?.registrar_window)})}
  if(method==='patch'&&match){const r=await offlineDb.get('document_requests',Number(match[1]));if(!r)fail('Request not found.',404);const action=body.action||body.status;const a=data.appointments.find(a=>a.document_request_id===r.id&&activeStatuses.includes(a.status));let demoCode;if(action==='approve'&&r.status==='pending'){if(!a)fail('Assign an appointment date first.');r.status='approved';r.approved_at=new Date().toISOString();r.verification_code=String(Math.floor(100000+Math.random()*900000));demoCode=r.verification_code;a.status='confirmed';await offlineDb.put('appointments',a)}else if(action==='reject'&&r.status==='pending'){r.status='rejected';r.rejected_at=new Date().toISOString();r.remarks=body.reason;if(a){a.status='cancelled';await offlineDb.put('appointments',a)}}else if(['complete','cancel'].includes(action)&&r.status==='approved'&&r.code_verified_at){r.status=action==='complete'?'completed':'cancelled';r[`${r.status}_at`]=new Date().toISOString();if(a){a.status=r.status;a[`${r.status}_at`]=new Date().toISOString();await offlineDb.put('appointments',a)}}else fail('Invalid workflow transition.');await offlineDb.put('document_requests',r);const fresh=await hydrate();return wrap({...fresh.hydratedRequests.find(x=>x.id===r.id),...(demoCode?{_demo_claim_code:demoCode}:{})})}
  match=path.match(/^\/registrar\/document-requests\/(\d+)\/appointment$/)
  if(method==='post'&&match){const r=await offlineDb.get('document_requests',Number(match[1]));if(!r||r.status!=='pending')fail('Only pending requests can be assigned.');const selected=body.appointment_date, day=new Date(`${selected}T00:00:00`).getDay();if(selected<today()||day===0||day===6)fail('That date is unavailable.');let a=data.appointments.find(a=>a.document_request_id===r.id&&activeStatuses.includes(a.status));const type=data.types.find(t=>t.id===r.document_type_id),options=windowOptionsFor(type?.document_name,type?.registrar_window),window=body.service_window||a?.service_window||(options.length===1?options[0]:'');if(!options.includes(window))fail('Select a valid registrar window for this document.');const others=data.appointments.filter(item=>item.appointment_date===selected&&activeStatuses.includes(item.status)&&item.id!==a?.id),daily=await offlineDb.get('settings',`capacity-${selected}`);if(others.length>=Number(daily?.capacity||5))fail('This appointment date is full.');const windowLimit=await offlineDb.get('settings',`window-capacity-${selected}-${window}`),windowDefault=await offlineDb.get('settings',`window-default-${window}`);if(others.filter(item=>item.service_window===window||!item.service_window).length>=Number(windowLimit?.capacity||windowDefault?.capacity||100))fail(`${window} is full on this date.`);if(a){a.appointment_date=selected;a.service_window=window}else{a={id:await offlineDb.nextId('appointments'),document_request_id:r.id,student_id:r.student_id,appointment_date:selected,appointment_time:'09:00:00',service_window:window,status:'pending',created_at:new Date().toISOString()}}await offlineDb.put('appointments',a);const fresh=await hydrate();return wrap(fresh.hydratedRequests.find(x=>x.id===r.id))}
  if(method==='post'&&path==='/registrar/document-requests/verify-code'){const r=data.requests.find(r=>r.status==='approved'&&r.verification_code===body.verification_code);if(!r)fail('The verification code is invalid.');if(r.code_verified_at)fail('This verification code has already been used.');const a=data.appointments.find(a=>a.document_request_id===r.id&&a.status==='confirmed');if(!a)fail('This code has no confirmed appointment.');if(a.appointment_date<today())fail('This appointment date has passed. Reschedule the request before release.');if(a.appointment_date>today()&&!(body.early_release_confirmed===true&&body.document_ready_confirmed===true))return wrap({...data.hydratedRequests.find(x=>x.id===r.id),requires_early_release_confirmation:true});r.code_verified_at=new Date().toISOString();await offlineDb.put('document_requests',r);const fresh=await hydrate();return wrap(fresh.hydratedRequests.find(x=>x.id===r.id))}
  match=path.match(/^\/registrar\/document-requests\/(\d+)\/resend-claim-code$/)
  if(method==='post'&&match){const r=await offlineDb.get('document_requests',Number(match[1])),a=data.appointments.find(a=>a.document_request_id===r?.id&&a.status==='confirmed');if(!r||r.status!=='approved'||r.code_verified_at||!a||a.appointment_date<today())fail('A new claim code cannot be issued for this request.');r.verification_code=String(Math.floor(100000+Math.random()*900000));await offlineDb.put('document_requests',r);const fresh=await hydrate();return wrap({...fresh.hydratedRequests.find(x=>x.id===r.id),_demo_claim_code:r.verification_code})}
  if(method==='get'&&path==='/registrar/appointments'){let rows=data.hydratedAppointments.filter(a=>a.document_request?.status==='approved');if(params.date)rows=rows.filter(a=>a.appointment_date===params.date);return wrap(paginator(rows))}
  match=path.match(/^\/registrar\/appointments\/(\d+)$/)
  if(method==='patch'&&match){const a=await offlineDb.get('appointments',Number(match[1]));if(!a)fail('Appointment not found.',404);if(a.document_request_id)fail('Use the document request workflow to change a linked appointment.');fail('Invalid appointment transition.')}
  if(method==='get'&&path==='/registrar/document-types')return wrap(data.types)
  if(method==='get'&&path==='/registrar/appointment-availability/settings')return wrap(await offlineDb.get('settings','availability'))
  if(method==='patch'&&path==='/registrar/appointment-availability/settings'){const row={...(await offlineDb.get('settings','availability')),...body,id:'availability'};await offlineDb.put('settings',row);return wrap(row)}
  if(method==='get'&&path==='/registrar/appointment-availability/calendar'){const [year,month]=params.month.split('-').map(Number),days=new Date(year,month,0).getDate(),rows=[],windowDefaults={};for(const window of registrarWindows){windowDefaults[window]=(await offlineDb.get('settings',`window-default-${window}`))?.capacity||100}for(let d=1;d<=days;d++){const date=`${params.month}-${String(d).padStart(2,'0')}`,override=await offlineDb.get('settings',`capacity-${date}`),capacity=override?.capacity||5,bookings=data.appointments.filter(a=>a.appointment_date===date&&activeStatuses.includes(a.status)),windows={};for(const window of registrarWindows){const custom=await offlineDb.get('settings',`window-capacity-${date}-${window}`);windows[window]={booked:bookings.filter(a=>a.service_window===window).length,unassigned:bookings.filter(a=>!a.service_window).length,capacity:custom?.capacity||windowDefaults[window],has_custom_capacity:Boolean(custom)}}rows.push({date,booked:bookings.length,capacity,has_custom_capacity:capacity!==5,windows})}return wrap({days:rows,default_capacity:5,default_window_capacity:100,window_defaults:windowDefaults,settings:await offlineDb.get('settings','availability'),blocked_dates:(await offlineDb.all('blocked_dates')).filter(b=>b.is_active!==false&&b.blocked_date.startsWith(params.month))})}
  match=path.match(/^\/registrar\/appointment-availability\/capacity\/(\d{4}-\d{2}-\d{2})$/)
  if(method==='put'&&match){const row={id:`capacity-${match[1]}`,appointment_date:match[1],capacity:Number(body.capacity)};await offlineDb.put('settings',row);return wrap(row)}
  match=path.match(/^\/registrar\/appointment-availability\/capacity\/(\d{4}-\d{2}-\d{2})\/windows\/(Window%20[1-4]|Window [1-4])$/)
  if(method==='put'&&match){const window=decodeURIComponent(match[2]),capacity=Number(body.capacity),booked=data.appointments.filter(a=>a.appointment_date===match[1]&&activeStatuses.includes(a.status)&&(a.service_window===window||!a.service_window)).length;if(!Number.isInteger(capacity)||capacity<1||capacity>100||capacity<booked)fail('Window capacity cannot be lower than the booked count.');const row={id:`window-capacity-${match[1]}-${window}`,appointment_date:match[1],service_window:window,capacity};await offlineDb.put('settings',row);return wrap(row)}
  match=path.match(/^\/registrar\/appointment-availability\/windows\/(Window%20[1-4]|Window [1-4])\/default$/)
  if(method==='put'&&match){const window=decodeURIComponent(match[1]),capacity=Number(body.capacity);if(!Number.isInteger(capacity)||capacity<1||capacity>100)fail('Default capacity must be between 1 and 100.');const future=data.appointments.filter(a=>a.appointment_date>=today()&&activeStatuses.includes(a.status)&&(a.service_window===window||!a.service_window));for(const date of new Set(future.map(a=>a.appointment_date))){const custom=await offlineDb.get('settings',`window-capacity-${date}-${window}`);if(!custom&&future.filter(a=>a.appointment_date===date).length>capacity)fail(`${date} already has appointments counted toward ${window}.`)}const row={id:`window-default-${window}`,service_window:window,capacity};await offlineDb.put('settings',row);return wrap(row)}
  if(method==='get'&&path==='/registrar/appointment-blocked-dates')return wrap(await offlineDb.all('blocked_dates'))
  if(method==='post'&&path==='/registrar/appointment-blocked-dates'){const row={id:await offlineDb.nextId('blocked_dates'),...body};await offlineDb.put('blocked_dates',row);return wrap(row,201)}
  match=path.match(/^\/registrar\/appointment-blocked-dates\/(\d+)$/)
  if(method==='patch'&&match){const row={...(await offlineDb.get('blocked_dates',Number(match[1]))),...body,id:Number(match[1])};await offlineDb.put('blocked_dates',row);return wrap(row)}
  if(method==='delete'&&match){await offlineDb.remove('blocked_dates',Number(match[1]));return wrap({message:'Blocked date removed.'})}
  if(method==='post'&&path==='/registrar/document-types'){const row={id:await offlineDb.nextId('document_types'),...body};await offlineDb.put('document_types',row);return wrap(row,201)}
  match=path.match(/^\/registrar\/document-types\/(\d+)$/)
  if(method==='patch'&&match){const row={...(await offlineDb.get('document_types',Number(match[1]))),...body,id:Number(match[1])};await offlineDb.put('document_types',row);return wrap(row)}
  if(method==='get'&&path==='/registrar/dashboard')return wrap({summary:{pending_requests:data.requests.filter(r=>r.status==='pending').length,processing_requests:data.requests.filter(r=>r.status==='processing').length,todays_appointments:data.appointments.filter(a=>a.appointment_date===today()).length},recent_requests:data.hydratedRequests.slice(-5),todays_appointments:data.hydratedAppointments.filter(a=>a.appointment_date===today())})
  fail(`Offline demo does not support ${method.toUpperCase()} ${path}.`,501)
}
async function monitoredDispatch(method, url, body, config) {
  const request = performanceMonitor.beginApiRequest(method, url, '', config?.params)
  try {
    const response = await dispatch(method, url, body, config)
    performanceMonitor.endApiRequest(request, response.status, response.data)
    return response
  } catch (error) {
    performanceMonitor.endApiRequest(request, error.response?.status, error.response?.data)
    throw error
  }
}

export function createOfflineApiClient(){return {get:(u,c)=>monitoredDispatch('get',u,{},c),delete:(u,c)=>monitoredDispatch('delete',u,{},c),post:(u,b,c)=>monitoredDispatch('post',u,b,c),put:(u,b,c)=>monitoredDispatch('put',u,b,c),patch:(u,b,c)=>monitoredDispatch('patch',u,b,c)}}
