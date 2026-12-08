import AuthenticatedLayout from '@/layouts/AuthenticatedLayout';
import { Head } from '@inertiajs/react';
import axios from 'axios';
import { Download, FileClock, RefreshCw } from 'lucide-react';
import { useEffect, useState } from 'react';
import { ModernBadge, ModernButton, ModernTable, ToastContainer, useModernToast } from '@/components/modern';
import { colors } from '@/lib/colors';

interface EdiLog { log_id: number; filename: string; direction: 'IN' | 'OUT'; transaction_count: number; status: string; attempts: number; created_at: string; }

export default function Logs() {
    const { toasts, removeToast, success, error } = useModernToast();
    const [logs, setLogs] = useState<EdiLog[]>([]);
    const [loading, setLoading] = useState(true);
    const [pagination, setPagination] = useState({ currentPage: 1, totalPages: 1, total: 0, perPage: 25 });

    const load = async (page = pagination.currentPage, perPage = pagination.perPage) => {
        setLoading(true);
        try {
            const response = await axios.get(`/api/edi/logs?page=${page}&per_page=${perPage}`);
            const data = response.data.data || {};
            setLogs(data.data || []);
            setPagination({ currentPage: data.current_page || page, totalPages: data.last_page || 1, total: data.total || 0, perPage: data.per_page || perPage });
        } catch { error('Unable to load EDI logs.'); }
        finally { setLoading(false); }
    };
    useEffect(() => { void load(1, 25); }, []);

    const retry = async (log: EdiLog) => {
        try { await axios.post(`/api/edi/logs/${log.log_id}/retry`); success(`Retry requested for ${log.filename}.`); await load(); }
        catch { error('Unable to retry this EDI delivery.'); }
    };

    return <AuthenticatedLayout><Head title="EDI Logs" /><div className="space-y-6"><div className="flex flex-wrap items-center justify-between gap-4"><div className="flex items-center gap-3"><div className="rounded-xl p-3" style={{ backgroundColor: colors.brand.primary }}><FileClock className="h-6 w-6 text-white" /></div><div><h1 className="text-3xl font-bold text-gray-900">EDI Logs</h1><p className="mt-1 text-sm text-gray-600">Delivery history, retries, and generated EDI files</p></div></div><ModernButton variant="secondary" onClick={() => void load(1, pagination.perPage)}><RefreshCw className="h-4 w-4" />Refresh</ModernButton></div><div className="rounded-xl border border-gray-200 bg-white p-5 shadow-sm"><ModernTable<EdiLog> loading={loading} data={logs} emptyMessage="No EDI delivery logs" pagination={{ ...pagination, onPageChange: (page) => void load(page, pagination.perPage), onPerPageChange: (perPage) => void load(1, perPage), rowsOptions: [10, 25, 50, 100] }} columns={[{ key: 'filename', label: 'File', render: (row) => <span className="font-mono text-xs">{row.filename}</span> }, { key: 'direction', label: 'Direction', render: (row) => <ModernBadge variant="default">{row.direction}</ModernBadge> }, { key: 'transaction_count', label: 'Transactions', render: (row) => row.transaction_count }, { key: 'attempts', label: 'Attempts', render: (row) => row.attempts }, { key: 'status', label: 'Status', render: (row) => <ModernBadge variant={row.status === 'sent' ? 'success' : row.status === 'failed' ? 'error' : 'default'}>{row.status}</ModernBadge> }, { key: 'created_at', label: 'Created', render: (row) => new Date(row.created_at).toLocaleString('en-PH', { timeZone: 'Asia/Manila' }) }, { key: 'actions', label: 'Actions', disableRowClick: true, render: (row) => <div className="flex items-center gap-2"><a className="inline-flex h-9 w-9 items-center justify-center rounded-lg bg-[#3E9AF4] text-white hover:bg-[#2563EB]" href={`/api/edi/logs/${row.log_id}/download`} title="Download EDI file"><Download className="h-4 w-4" /></a>{row.status === 'failed' ? <button className="inline-flex h-9 w-9 items-center justify-center rounded-lg bg-[#F59E0B] text-white hover:bg-[#D97706]" onClick={() => void retry(row)} title="Retry failed EDI delivery"><RefreshCw className="h-4 w-4" /></button> : null}</div> }]} /></div></div><ToastContainer toasts={toasts} removeToast={removeToast} /></AuthenticatedLayout>;
}
