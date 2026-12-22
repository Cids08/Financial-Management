import { useCallback, useRef, useState } from 'react'
import { apiFetch } from '../utils/api'

export function useBudgetRequests() {
  const [requests, setRequests] = useState([])
  const [meta, setMeta] = useState({ current_page: 1, last_page: 1, total: 0 })
  const [stats, setStats] = useState(null)
  const [loading, setLoading] = useState(true)
  const [saving, setSaving] = useState(false)
  const [error, setError] = useState(null)
  const listReq = useRef(0)
  const writes = useRef(0)

  const fetchRequests = useCallback(async (filters = {}, page = 1, perPage = 20) => {
    setLoading(true); setError(null)
    listReq.current += 1; const id = listReq.current
    try {
      const params = new URLSearchParams()
      ;['status','request_type','fiscal_year','department_id','search','archived'].forEach(k => { if (filters[k]) params.set(k, filters[k]) })
      params.set('per_page', perPage); params.set('page', page)
      const res = await apiFetch(`/api/budget-requests?${params}`)
      const json = await res.json()
      if (!res.ok || !json.success) throw new Error(json.message || 'Failed to load budget requests.')
      if (id !== listReq.current) return { success: true, superseded: true }
      setRequests(json.data); setMeta(json.meta || { current_page: 1, last_page: 1, total: 0 })
      return { success: true }
    } catch (err) {
      if (id !== listReq.current) return { success: true, superseded: true }
      setError(err.message); return { success: false, message: err.message }
    } finally { if (id === listReq.current) setLoading(false) }
  }, [])

  const fetchStats = useCallback(async () => {
    try {
      const res = await apiFetch('/api/budget-requests/stats')
      const json = await res.json(); if (!res.ok || !json.success) throw new Error(json.message || 'Failed to load stats.')
      setStats(json.data); return { success: true, data: json.data }
    } catch (err) { return { success: false, message: err.message } }
  }, [])

  const run = useCallback(async (fn) => { writes.current += 1; setSaving(true); try { return await fn() } finally { writes.current -= 1; if (writes.current === 0) setSaving(false) } }, [])

  const createRequest = useCallback((payload) => run(async () => {
    const res = await apiFetch('/api/budget-requests', { method: 'POST', body: JSON.stringify(payload) })
    const json = await res.json(); if (!res.ok || !json.success) return { success: false, message: json.message || 'Failed to create request.', errors: json.errors }
    return { success: true, data: json.data, message: json.message }
  }), [run])

  const updateRequest = useCallback((id, payload) => run(async () => {
    const res = await apiFetch(`/api/budget-requests/${id}`, { method: 'PUT', body: JSON.stringify(payload) })
    const json = await res.json(); if (!res.ok || !json.success) return { success: false, message: json.message || 'Failed to update request.', errors: json.errors }
    return { success: true, data: json.data, message: json.message }
  }), [run])

  const uploadPlan = useCallback((id, file) => run(async () => {
    const fd = new FormData(); fd.append('plan', file)
    const res = await apiFetch(`/api/budget-requests/${id}/plan`, { method: 'POST', body: fd })
    const json = await res.json(); if (!res.ok || !json.success) return { success: false, message: json.message || 'Failed to upload plan.', errors: json.errors }
    return { success: true, data: json.data }
  }), [run])

  const viewPlan = useCallback(async (id, targetWindow) => {
    try {
      const res = await apiFetch(`/api/budget-requests/${id}/plan/view`)
      const json = await res.json().catch(() => ({}))
      if (!res.ok || !json.success || !json?.data?.url) throw new Error(json.message || 'Failed to open plan.')
      if (targetWindow && !targetWindow.closed) targetWindow.location.href = json.data.url; else window.open(json.data.url, '_blank', 'noopener,noreferrer')
      return { success: true, viewedInline: true }
    } catch (err) { targetWindow?.close(); return { success: false, message: err.message } }
  }, [])

  const fetchPlanHistory = useCallback(async (id) => {
    try {
      const res = await apiFetch(`/api/budget-requests/${id}/plans`)
      const json = await res.json()
      if (!res.ok || !json.success) throw new Error(json.message || 'Failed to load plan history.')
      return { success: true, data: json.data }
    } catch (err) { return { success: false, message: err.message } }
  }, [])

  const viewPlanVersion = useCallback(async (id, documentId, targetWindow) => {
    try {
      const res = await apiFetch(`/api/budget-requests/${id}/plans/${documentId}/view`)
      const json = await res.json().catch(() => ({}))
      if (!res.ok || !json.success || !json?.data?.url) throw new Error(json.message || 'Failed to open this plan version.')
      if (targetWindow && !targetWindow.closed) targetWindow.location.href = json.data.url; else window.open(json.data.url, '_blank', 'noopener,noreferrer')
      return { success: true, viewedInline: true }
    } catch (err) { targetWindow?.close(); return { success: false, message: err.message } }
  }, [])

  const markUnderReview = useCallback((id) => run(async () => {
    const res = await apiFetch(`/api/budget-requests/${id}/under-review`, { method: 'PATCH' })
    const json = await res.json(); if (!res.ok || !json.success) return { success: false, message: json.message || 'Failed.' }
    return { success: true, data: json.data, message: json.message }
  }), [run])

  const reviewRequest = useCallback((id, payload) => run(async () => {
    const res = await apiFetch(`/api/budget-requests/${id}/review`, { method: 'PATCH', body: JSON.stringify(payload) })
    const json = await res.json(); if (!res.ok || !json.success) return { success: false, message: json.message || 'Failed.', errors: json.errors }
    return { success: true, data: json.data, message: json.message }
  }), [run])

  const approveRequest = useCallback((id, payload) => run(async () => {
    const res = await apiFetch(`/api/budget-requests/${id}/approve`, { method: 'PATCH', body: JSON.stringify(payload) })
    const json = await res.json(); if (!res.ok || !json.success) return { success: false, message: json.message || 'Failed to approve request.', errors: json.errors }
    return { success: true, data: json.data, message: json.message }
  }), [run])

  const syncRequests = useCallback((items) => run(async () => {
    const res = await apiFetch('/api/budget-requests/sync', { method: 'POST', body: JSON.stringify({ items }) })
    const json = await res.json(); if (!res.ok || !json.success) return { success: false, message: json.message || 'Sync failed.', errors: json.errors }
    return { success: true, data: json.data, message: json.message }
  }), [run])

  const archiveRequest = useCallback((id) => run(async () => {
    const res = await apiFetch(`/api/budget-requests/${id}/archive`, { method: 'PATCH' })
    const json = await res.json(); if (!res.ok || !json.success) return { success: false, message: json.message || 'Failed to archive request.', errors: json.errors }
    return { success: true, message: json.message }
  }), [run])

  const restoreRequest = useCallback((id) => run(async () => {
    const res = await apiFetch(`/api/budget-requests/${id}/restore`, { method: 'PATCH' })
    const json = await res.json(); if (!res.ok || !json.success) return { success: false, message: json.message || 'Failed to restore request.', errors: json.errors }
    return { success: true, data: json.data, message: json.message }
  }), [run])

  return { requests, meta, stats, loading, saving, error, fetchRequests, fetchStats, createRequest, updateRequest, uploadPlan, viewPlan, fetchPlanHistory, viewPlanVersion, markUnderReview, reviewRequest, approveRequest, syncRequests, archiveRequest, restoreRequest }
}
