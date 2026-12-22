import { useEffect, useState } from 'react'
import { Search, Plus, FileText, CheckCircle2, XCircle, Clock, RefreshCw, AlertTriangle, Paperclip, Send, ArrowRightCircle, Archive, RotateCcw, Pencil, Info, History } from 'lucide-react'
import Breadcrumb from '../components/Breadcrumb'
import Button from '../components/Button'
import Modal from '../components/Modal'
import Pagination from '../components/Pagination'
import DetailRow from '../components/DetailRow'
import Tooltip from '../components/Tooltip'
import RowActions from '../components/RowActions'
import DocumentAction from '../components/DocumentAction'
import DocumentWorkspaceModal from '../components/DocumentWorkspaceModal'
import BudgetAccountAllocations from '../components/BudgetAccountAllocations'
import { TableSkeleton } from '../components/LoadingSkeleton'
import ResponsiveTable from '../components/ResponsiveTable'
import { useBudgetRequests } from '../hooks/useBudgetRequests'
import { useDepartments } from '../hooks/useDepartments'
import { usePermissions } from '../context/PermissionsContext'
import { formatCurrency } from '../utils/formatters'
import { MIN_INVOICE_AMOUNT, minHint } from '../utils/business'

const PER_PAGE = 20
const INPUT = 'w-full h-9 px-3 rounded-lg border border-border bg-bg text-sm text-ink placeholder:text-muted focus:outline-none focus:ring-2 focus:ring-primary/50'
const LABEL = 'block text-xs font-medium text-muted mb-1.5'
const STATUS_STYLE = {
  Submitted: 'border-status-info-border bg-status-info-bg text-status-info',
  'Under Review': 'border-status-warning-border bg-status-warning-bg text-status-warning',
  Approved: 'border-status-success-border bg-status-success-bg text-status-success',
  Returned: 'border-status-warning-border bg-status-warning-bg text-status-warning',
  Rejected: 'border-status-danger-border bg-status-danger-bg text-status-danger',
}
const STATUS_ICON = { Submitted: Send, 'Under Review': Clock, Approved: CheckCircle2, Returned: ArrowRightCircle, Rejected: XCircle }
const StatusBadge = ({ status }) => { const Icon = STATUS_ICON[status] || Clock; return <span className={`inline-flex items-center gap-1 whitespace-nowrap rounded-md border px-2 py-0.5 text-[11px] font-semibold ${STATUS_STYLE[status] || 'border-border bg-bg text-muted'}`}><Icon size={11} aria-hidden="true" />{status}</span> }
const empty = () => ({ department_id: '', request_type: 'Budget Plan', fiscal_year: new Date().getFullYear(), requested_amount: '', purpose: '', remarks: '' })
const emptyApproval = (r) => ({ budget_name: r ? `${r.department_name || 'Department'} ${r.request_type} FY${r.fiscal_year}` : '', budget_type: r?.request_type === 'Emergency Budget' ? 'Emergency' : 'Operational', allocated_amount: r?.requested_amount || '', warning_percentage: 80, start_date: r ? `${r.fiscal_year}-01-01` : '', end_date: r ? `${r.fiscal_year}-12-31` : '', remarks: r?.purpose || '', review_notes: '', account_allocations: [] })

export default function BudgetRequests({ crumbs }) {
  const { hasPermission } = usePermissions()
  const canManage = hasPermission('budgets.manage')
  const canApprove = hasPermission('budgets.approve')
  const { requests, meta, stats, loading, saving, error, fetchRequests, fetchStats, createRequest, updateRequest, uploadPlan, viewPlan, fetchPlanHistory, viewPlanVersion, markUnderReview, reviewRequest, approveRequest, archiveRequest, restoreRequest } = useBudgetRequests()
  const { departments, fetchDepartments } = useDepartments()
  const [search, setSearch] = useState('')
  const [status, setStatus] = useState('all')
  const [showArchived, setShowArchived] = useState(false)
  const [page, setPage] = useState(1)
  const [modal, setModal] = useState(null)
  const [form, setForm] = useState(empty())
  const [approval, setApproval] = useState(emptyApproval())
  const [planFile, setPlanFile] = useState(null)
  const [fieldErrors, setFieldErrors] = useState({})
  const [detail, setDetail] = useState(null)
  const [documentTarget, setDocumentTarget] = useState(null)
  const [notice, setNotice] = useState('')

  const load = (p = page) => fetchRequests({ search: search || undefined, status: status === 'all' ? undefined : status, archived: showArchived ? 1 : undefined }, p, PER_PAGE)
  useEffect(() => { fetchStats() }, [fetchStats])
  useEffect(() => { fetchDepartments({ status: 'Active' }, 1, 200) }, [fetchDepartments])
  useEffect(() => { const t = setTimeout(() => { setPage(1); load(1) }, 300); return () => clearTimeout(t) }, [search, status, showArchived]) // eslint-disable-line react-hooks/exhaustive-deps

  const refresh = async () => { await Promise.all([load(page), fetchStats()]) }
  const flash = (msg) => { setNotice(msg); setTimeout(() => setNotice(''), 5000) }
  const openCreate = () => { setForm(empty()); setPlanFile(null); setFieldErrors({}); setModal({ mode: 'create' }) }
  const openEdit = (r) => { setForm({ department_id: r.department_id, request_type: r.request_type, fiscal_year: r.fiscal_year, requested_amount: r.requested_amount, purpose: r.purpose || '', remarks: r.remarks || '' }); setPlanFile(null); setFieldErrors({}); setModal({ mode: 'edit', record: r }) }
  const openApprove = (r) => { setApproval(emptyApproval(r)); setFieldErrors({}); setModal({ mode: 'approve', record: r }) }
  const openReview = (r) => { setApproval({ ...emptyApproval(r), review_notes: r.review_notes || '' }); setFieldErrors({}); setModal({ mode: 'review', record: r }) }

  const saveRequest = async (e) => {
    e.preventDefault(); setFieldErrors({})
    const payload = { ...form, department_id: Number(form.department_id), fiscal_year: Number(form.fiscal_year), requested_amount: Number(form.requested_amount) }
    const isEdit = modal?.mode === 'edit'
    const res = isEdit ? await updateRequest(modal.record.id, payload) : await createRequest(payload)
    if (!res.success) { setFieldErrors(res.errors || { form: res.message }); return }
    const id = isEdit ? modal.record.id : res.data.id
    if (planFile) { const up = await uploadPlan(id, planFile); if (!up.success) { setFieldErrors({ form: up.message || 'Request saved but plan upload failed.' }); refresh(); return } }
    setModal(null); flash(res.message || (isEdit ? 'Request updated.' : 'Request submitted.')); refresh()
  }
  const doReview = async (statusValue) => {
    if (!modal?.record) return
    const res = await reviewRequest(modal.record.id, { status: statusValue, review_notes: approval.review_notes || undefined })
    if (!res.success) { setFieldErrors(res.errors || { form: res.message }); return }
    setModal(null); flash(res.message || 'Request updated.'); refresh()
  }
  const doMarkReview = async (r) => { const res = await markUnderReview(r.id); flash(res.success ? res.message : (res.message || 'Failed.')); if (res.success) refresh() }
  const doApprove = async (e) => {
    e.preventDefault(); if (!modal?.record) return; setFieldErrors({})
    const payload = { ...approval, allocated_amount: Number(approval.allocated_amount), warning_percentage: approval.warning_percentage === '' ? undefined : Number(approval.warning_percentage), account_allocations: (approval.account_allocations || []).map((a) => ({ account_id: Number(a.account_id), allocated_amount: Number(a.allocated_amount) })) }
    const res = await approveRequest(modal.record.id, payload)
    if (!res.success) { setFieldErrors(res.errors || { form: res.message }); return }
    setModal(null); flash(res.message || 'Budget request approved.'); refresh()
  }
  const viewReqPlan = async (r) => {
    const targetWindow = window.open('', '_blank')
    if (!targetWindow) { flash('Allow pop-ups for this site, then select View plan again.'); return }
    const res = await viewPlan(r.id, targetWindow)
    if (!res.success) flash(res.message || 'Could not open plan.')
    else if (!res.viewedInline) flash("This file type can't be previewed in-browser, so it's been downloaded instead.")
  }
  const attachPlanDocument = async (file) => {
    if (!documentTarget) return { success: false, message: 'No budget plan selected.' }
    return uploadPlan(documentTarget.id, file)
  }
  const handlePlanUploaded = () => {
    setDetail((current) => current?.id === documentTarget?.id ? { ...current, has_plan: true } : current)
    refresh()
  }
  const doArchiveToggle = async (r) => {
    const res = r.deleted_at ? await restoreRequest(r.id) : await archiveRequest(r.id)
    flash(res.success ? (res.message || (r.deleted_at ? 'Request restored.' : 'Request archived.')) : (res.message || 'Failed.'))
    if (res.success) refresh()
  }

  const statCards = [
    { label: 'Submitted', value: stats?.submitted ?? '—', icon: Send, color: 'text-blue-600', onClick: () => { setStatus('Submitted'); setPage(1) } },
    { label: 'Under Review', value: stats?.under_review ?? '—', icon: Clock, color: 'text-amber-600', onClick: () => { setStatus('Under Review'); setPage(1) } },
    { label: 'Approved', value: stats?.approved ?? '—', icon: CheckCircle2, color: 'text-status-success', onClick: () => { setStatus('Approved'); setPage(1) } },
    { label: 'Returned/Rejected', value: stats?.returned ?? '—', icon: XCircle, color: 'text-status-danger', onClick: () => { setStatus('Returned'); setPage(1) } },
  ]

  return (
    <div className="space-y-5">
      <Breadcrumb crumbs={crumbs || ['Financial Transactions', 'Budget Plans']} />
      <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
        <div>
          <h1 className="text-2xl font-bold tracking-tight text-ink">Budget Plans</h1>
          <p className="mt-1 text-sm text-muted">Department budget plans and emergency requests. Review completeness, then approve to create a monitored budget.</p>
        </div>
        <div className="flex gap-2">
          <Button variant="secondary" icon={RefreshCw} onClick={refresh}>Refresh</Button>
          {canManage && <Button icon={Plus} onClick={openCreate}>New Plan</Button>}
        </div>
      </div>

      {notice && <div className="rounded-lg border border-status-success-border bg-status-success-bg px-4 py-3 text-sm text-status-success">{notice}</div>}
      {error && <div className="rounded-lg border border-status-danger-border bg-status-danger-bg px-4 py-3 text-sm text-status-danger">{error}</div>}

      <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
        {statCards.map((s) => { const Icon = s.icon; const active = status === s.label || (s.label === 'Returned/Rejected' && (status === 'Returned' || status === 'Rejected')); return (
          <button key={s.label} type="button" onClick={s.onClick} className={`rounded-xl border border-border bg-surface p-4 text-left shadow-card hover:shadow-card-hover ${active ? 'ring-2 ring-primary/30' : ''}`}>
            <div className="flex items-center justify-between"><span className="text-xs font-medium text-muted">{s.label}</span><Icon size={16} className={s.color} /></div>
            <div className="mt-2 text-2xl font-bold text-ink">{s.value}</div>
          </button>
        )})}
      </div>

      <div className="flex flex-col gap-3 rounded-xl border border-border bg-surface p-4 shadow-card sm:flex-row">
        <div className="relative flex-1"><Search size={16} className="absolute left-3 top-1/2 -translate-y-1/2 text-muted" /><input value={search} onChange={(e) => setSearch(e.target.value)} className={`${INPUT} pl-9`} placeholder="Search request code, department, purpose..." /></div>
        <select value={status} onChange={(e) => { setStatus(e.target.value); setPage(1) }} className={`${INPUT} sm:w-48`}>
          <option value="all">All statuses</option>
          {['Submitted', 'Under Review', 'Approved', 'Returned', 'Rejected'].map((s) => <option key={s} value={s}>{s}</option>)}
        </select>
        <label className="inline-flex items-center gap-2 text-sm text-muted"><input type="checkbox" checked={showArchived} onChange={(e) => { setShowArchived(e.target.checked); setPage(1) }} />Show archived</label>
      </div>

      <div className="rounded-xl border border-border bg-surface shadow-card">
        {loading ? <div className="overflow-x-auto"><table className="w-full text-sm"><tbody><TableSkeleton columns={7} rows={6} /></tbody></table></div> : (
          <ResponsiveTable className="w-full text-sm">
              <thead><tr className="border-b border-border bg-bg/60 text-left text-xs font-semibold uppercase tracking-wide text-muted">
                <th className="px-4 py-3">Request</th><th className="px-4 py-3">Department</th><th className="px-4 py-3">Type</th><th className="px-4 py-3">FY</th><th className="px-4 py-3 text-right">Amount</th><th className="px-4 py-3">Status</th><th className="px-4 py-3 text-right">Actions</th>
              </tr></thead>
              <tbody>
                {requests.length === 0 ? <tr><td colSpan={7} className="px-4 py-10 text-center text-sm text-muted">No budget plans found.</td></tr> : requests.map((r) => {
                  return (
                    <tr key={r.id} className="border-b border-border/60 last:border-0 hover:bg-bg/40">
                      <td className="px-4 py-3"><div className="font-medium text-ink">{r.request_code}</div><div className="max-w-55 truncate text-xs text-muted">{r.purpose || r.remarks || '—'}</div>{r.has_plan ? <div className="mt-1 flex items-center gap-1 text-[11px] font-medium text-status-success"><FileText size={11} />Plan attached</div> : <div className="mt-1 flex items-center gap-1 text-[11px] font-medium text-status-warning"><AlertTriangle size={11} />No plan attached</div>}</td>
                      <td className="px-4 py-3 text-ink">{r.department_name || '—'}</td>
                      <td className="px-4 py-3"><span className={`inline-flex rounded-md border px-2 py-0.5 text-[11px] font-semibold ${r.request_type === 'Emergency Budget' ? 'border-status-danger-border bg-status-danger-bg text-status-danger' : 'border-primary/30 bg-primary/10 text-primary-dark'}`}>{r.request_type}</span></td>
                      <td className="px-4 py-3 text-ink">FY{r.fiscal_year}</td>
                      <td className="px-4 py-3 text-right font-medium tabular-nums text-ink">{formatCurrency(r.requested_amount)}</td>
                      <td className="px-4 py-3"><StatusBadge status={r.status} /></td>
                      <td className="px-4 py-3.5 text-right">
                        <RowActions>
                          {canApprove && !showArchived && r.status === 'Submitted' && <button type="button" onClick={() => doMarkReview(r)} className="inline-flex items-center gap-1.5 rounded-lg border border-status-warning-border bg-status-warning-bg px-2.5 py-1 text-xs font-semibold text-status-warning hover:opacity-90"><Clock size={13} />Mark Review</button>}
                          {canApprove && !showArchived && (r.status === 'Submitted' || r.status === 'Under Review') && <button type="button" onClick={() => openReview(r)} className="inline-flex items-center gap-1 rounded-lg border border-status-danger-border bg-status-danger-bg px-2.5 py-1 text-xs font-semibold text-status-danger hover:opacity-90"><XCircle size={13} />Return/Reject</button>}
                          {canApprove && !showArchived && (r.status === 'Submitted' || r.status === 'Under Review') && <button type="button" onClick={() => openApprove(r)} className="inline-flex items-center gap-1.5 rounded-lg bg-status-success px-2.5 py-1 text-xs font-semibold text-white hover:opacity-90"><CheckCircle2 size={13} />Approve</button>}
                          <DocumentAction attached={r.has_plan} label={r.request_code} onClick={() => setDocumentTarget(r)} />
                          <Tooltip label="View request details" align="end"><button type="button" aria-label={`View budget plan ${r.request_code}`} onClick={() => setDetail(r)} className="flex h-8 w-8 items-center justify-center rounded-lg text-muted hover:bg-bg hover:text-ink"><Info size={15} /></button></Tooltip>
                          {canManage && !showArchived && r.status !== 'Approved' && <Tooltip label="Edit budget plan" align="end"><button type="button" aria-label={`Edit budget plan ${r.request_code}`} onClick={() => openEdit(r)} className="flex h-8 w-8 items-center justify-center rounded-lg text-muted hover:bg-bg hover:text-ink"><Pencil size={15} /></button></Tooltip>}
                          {canManage && r.status !== 'Approved' && <Tooltip label={showArchived ? 'Restore budget plan' : 'Archive budget plan'} align="end"><button type="button" aria-label={`${showArchived ? 'Restore' : 'Archive'} budget plan ${r.request_code}`} onClick={() => doArchiveToggle(r)} className="flex h-8 w-8 items-center justify-center rounded-lg text-muted hover:bg-bg hover:text-ink">{showArchived ? <RotateCcw size={15} /> : <Archive size={15} />}</button></Tooltip>}
                        </RowActions>
                      </td>
                    </tr>
                  )
                })}
              </tbody>
          </ResponsiveTable>
        )}
        {meta.last_page > 1 && <div className="border-t border-border px-4 py-3"><Pagination page={meta.current_page} totalPages={meta.last_page} onPageChange={(p) => { setPage(p); load(p) }} /></div>}
      </div>

      <Modal
        open={!!detail && !documentTarget}
        onClose={() => setDetail(null)}
        title={detail?.request_code || 'Budget Plan Details'}
        maxWidth="max-w-2xl"
        footer={detail && <>
          <Button variant="secondary" onClick={() => setDetail(null)}>Close</Button>
          <Button variant="secondary" icon={History} onClick={() => setDocumentTarget(detail)}>View documents</Button>
          {detail.has_plan && <Button variant="primary" icon={FileText} onClick={() => viewReqPlan(detail)}>View current plan</Button>}
        </>}
      >
        {detail && <div className="space-y-1">
          <DetailRow label="Department" value={detail.department_name} />
          <DetailRow label="Request type" value={detail.request_type} />
          <DetailRow label="Fiscal year" value={`FY${detail.fiscal_year}`} />
          <DetailRow label="Requested amount" value={formatCurrency(detail.requested_amount)} />
          <DetailRow label="Purpose" value={detail.purpose || '—'} />
          <DetailRow label="Status" value={<StatusBadge status={detail.status} />} />
          <DetailRow label="Source" value={detail.source === 'external_sync' ? 'External sync (department system)' : 'Internal (Finance/manual)'} />
          <DetailRow label="Budget plan" value={detail.has_plan ? (detail.plan_file_name || 'Attached') : <span className="inline-flex items-center gap-1 text-status-warning"><AlertTriangle size={12} />Missing</span>} />
          <DetailRow label="Review notes" value={detail.review_notes || '—'} />
          {detail.approved_budget_id && <p className="pt-2 text-xs text-status-success">Approved and linked to Budget #{detail.approved_budget_id} for monitoring.</p>}
        </div>}
      </Modal>

      <Modal open={modal?.mode === 'create' || modal?.mode === 'edit'} onClose={() => setModal(null)} title={modal?.mode === 'edit' ? 'Edit Budget Plan' : 'New Budget Plan'} maxWidth="max-w-2xl">
        <form onSubmit={saveRequest} className="space-y-4">
          {fieldErrors.form && <p className="rounded-lg bg-status-danger-bg px-3 py-2 text-sm text-status-danger">{fieldErrors.form}</p>}
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div><label className={LABEL}>Department *</label><select className={INPUT} value={form.department_id} onChange={(e) => setForm((f) => ({ ...f, department_id: e.target.value }))} required><option value="">Select department</option>{departments.map((d) => <option key={d.department_id || d.id} value={d.department_id || d.id}>{d.department_name}</option>)}</select>{fieldErrors.department_id && <p className="mt-1 text-xs text-status-danger">{fieldErrors.department_id}</p>}</div>
            <div><label className={LABEL}>Request type *</label><select className={INPUT} value={form.request_type} onChange={(e) => setForm((f) => ({ ...f, request_type: e.target.value }))}><option value="Budget Plan">Budget Plan</option><option value="Emergency Budget">Emergency Budget</option></select></div>
            <div><label className={LABEL}>Fiscal year *</label><input type="number" className={INPUT} value={form.fiscal_year} onChange={(e) => setForm((f) => ({ ...f, fiscal_year: e.target.value }))} min={new Date().getFullYear()} max={new Date().getFullYear() + 5} required /></div>
            <div><label className={LABEL}>Requested amount (PHP) *</label><input type="number" step="0.01" min={MIN_INVOICE_AMOUNT} className={INPUT} value={form.requested_amount} onChange={(e) => setForm((f) => ({ ...f, requested_amount: e.target.value }))} placeholder="0.00" required /><p className="mt-1 text-xs text-muted">{minHint()}</p>{fieldErrors.requested_amount && <p className="mt-1 text-xs text-status-danger">{fieldErrors.requested_amount}</p>}</div>
          </div>
          <div><label className={LABEL}>Purpose / justification</label><input className={INPUT} value={form.purpose} onChange={(e) => setForm((f) => ({ ...f, purpose: e.target.value }))} placeholder="What this budget is for" /></div>
          <div><label className={LABEL}>Remarks</label><input className={INPUT} value={form.remarks} onChange={(e) => setForm((f) => ({ ...f, remarks: e.target.value }))} placeholder="Optional notes" /></div>
          <div><label className={LABEL}>Budget plan document {modal?.mode === 'create' ? '(recommended)' : '(replace optional)'}</label>
            <label className="flex cursor-pointer items-center gap-2 rounded-lg border border-dashed border-border px-3 py-3 text-xs text-muted hover:border-primary/40"><Paperclip size={14} />{planFile ? planFile.name : 'Attach PDF/Word/Excel (max 10MB)'}<input type="file" className="hidden" accept=".pdf,.doc,.docx,.xls,.xlsx" onChange={(e) => setPlanFile(e.target.files?.[0] || null)} /></label>
            {modal?.record?.has_plan && !planFile && <p className="mt-1 text-xs text-status-success">Current plan attached. Upload a file only to replace it.</p>}
          </div>
          <div className="flex justify-end gap-2 pt-2"><Button type="button" variant="secondary" onClick={() => setModal(null)}>Cancel</Button><Button type="submit" loading={saving}>{modal?.mode === 'edit' ? 'Save Changes' : 'Submit Request'}</Button></div>
        </form>
      </Modal>

      <Modal open={modal?.mode === 'review'} onClose={() => setModal(null)} title="Review Budget Request" maxWidth="max-w-lg">
        <div className="space-y-4">
          {fieldErrors.form && <p className="rounded-lg bg-status-danger-bg px-3 py-2 text-sm text-status-danger">{fieldErrors.form}</p>}
          <p className="text-sm text-muted">Request <span className="font-medium text-ink">{modal?.record?.request_code}</span> — {modal?.record?.department_name} ({modal?.record?.request_type}, FY{modal?.record?.fiscal_year}).</p>
          <div><label className={LABEL}>Review notes</label><textarea className={`${INPUT} min-h-22.5 py-2`} value={approval.review_notes} onChange={(e) => setApproval((a) => ({ ...a, review_notes: e.target.value }))} placeholder="Explain what is missing or why it is returned/rejected" /></div>
          <div className="flex flex-wrap justify-end gap-2">
            <Button type="button" variant="secondary" onClick={() => setModal(null)}>Cancel</Button>
            <Button type="button" variant="secondary" onClick={() => doReview('Under Review')} loading={saving}>Mark Under Review</Button>
            <Button type="button" variant="secondary" onClick={() => doReview('Returned')} loading={saving}>Return</Button>
            <Button type="button" className="bg-status-danger! text-white! hover:bg-status-danger/90!" onClick={() => doReview('Rejected')} loading={saving}>Reject</Button>
          </div>
        </div>
      </Modal>

      <Modal open={modal?.mode === 'approve'} onClose={() => setModal(null)} title="Approve & Create Budget" maxWidth="max-w-3xl">
        <form onSubmit={doApprove} className="space-y-4">
          {fieldErrors.form && <p className="rounded-lg bg-status-danger-bg px-3 py-2 text-sm text-status-danger">{fieldErrors.form}</p>}
          {!modal?.record?.has_plan && <div className="rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-800">No budget plan attached. Attach a plan before approval.</div>}
          <div className="rounded-lg border border-border bg-bg/50 px-3 py-2 text-xs text-muted">Approving will create an <span className="font-medium text-ink">Active</span> budget for monitoring using this request's department/FY.</div>
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div><label className={LABEL}>Budget name *</label><input className={INPUT} value={approval.budget_name} onChange={(e) => setApproval((a) => ({ ...a, budget_name: e.target.value }))} required /></div>
            <div><label className={LABEL}>Budget type *</label><select className={INPUT} value={approval.budget_type} onChange={(e) => setApproval((a) => ({ ...a, budget_type: e.target.value }))}><option>Operational</option><option>Capital</option><option>Project</option><option>Emergency</option><option>Other</option></select></div>
            <div><label className={LABEL}>Approved amount (PHP) *</label><input type="number" step="0.01" min={MIN_INVOICE_AMOUNT} className={INPUT} value={approval.allocated_amount} onChange={(e) => setApproval((a) => ({ ...a, allocated_amount: e.target.value }))} required /></div>
            <div><label className={LABEL}>Warning %</label><input type="number" min="1" max="100" className={INPUT} value={approval.warning_percentage} onChange={(e) => setApproval((a) => ({ ...a, warning_percentage: e.target.value }))} /></div>
            <div><label className={LABEL}>Start date *</label><input type="date" className={INPUT} value={approval.start_date} onChange={(e) => setApproval((a) => ({ ...a, start_date: e.target.value }))} required /></div>
            <div><label className={LABEL}>End date *</label><input type="date" className={INPUT} value={approval.end_date} onChange={(e) => setApproval((a) => ({ ...a, end_date: e.target.value }))} required /></div>
          </div>
          <div><label className={LABEL}>Remarks</label><input className={INPUT} value={approval.remarks} onChange={(e) => setApproval((a) => ({ ...a, remarks: e.target.value }))} /></div>
          <BudgetAccountAllocations value={approval.account_allocations} onChange={(account_allocations) => setApproval((a) => ({ ...a, account_allocations }))} total={approval.allocated_amount} />
          {fieldErrors.account_allocations && <p className="text-xs text-status-danger">{fieldErrors.account_allocations}</p>}
          <div><label className={LABEL}>Approval notes</label><input className={INPUT} value={approval.review_notes} onChange={(e) => setApproval((a) => ({ ...a, review_notes: e.target.value }))} placeholder="Optional" /></div>
          <div className="flex justify-end gap-2 pt-2"><Button type="button" variant="secondary" onClick={() => setModal(null)}>Cancel</Button><Button type="submit" loading={saving} disabled={!modal?.record?.has_plan}>Approve & Create Budget</Button></div>
        </form>
      </Modal>

      <DocumentWorkspaceModal
        open={!!documentTarget}
        onClose={() => setDocumentTarget(null)}
        record={documentTarget ? {
          id: documentTarget.id,
          label: documentTarget.request_code,
          description: `${documentTarget.department_name || 'Department'} · ${documentTarget.request_type} · FY${documentTarget.fiscal_year}`,
        } : null}
        title="Budget plan documents"
        extensions={['pdf', 'doc', 'docx', 'xls', 'xlsx']}
        canUpload={canManage && !documentTarget?.deleted_at && documentTarget?.status !== 'Approved'}
        fetchHistory={fetchPlanHistory}
        onUpload={attachPlanDocument}
        onUploaded={handlePlanUploaded}
        onView={viewPlanVersion}
      />
    </div>
  )
}
