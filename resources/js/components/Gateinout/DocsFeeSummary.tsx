import React from 'react';

export interface DocsFeePreview {
    is_exception: boolean;
    needs_size?: boolean;
    storage_days?: number;
    storage_rate?: number;
    handling_fee: number;
    docs_fee: number;
    storage_fee: number;
    total: number;
}

interface DocsFeeSummaryProps {
    gateStatus: 'IN' | 'OUT';
    preview: DocsFeePreview | null;
}

const formatAmount = (amount: number): string =>
    `\u20B1${amount.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;

export default function DocsFeeSummary({ gateStatus, preview }: DocsFeeSummaryProps) {
    if (!preview?.is_exception || preview.needs_size) return null;

    return (
        <div className="rounded-md border border-blue-200 bg-blue-50 p-4 text-sm text-gray-800">
            <div className="mb-3 font-semibold text-gray-900">
                Docs Fee Computation - Gate {gateStatus}
                {gateStatus === 'OUT' && (
                    <span className="ml-2 font-normal text-gray-600">
                        ({preview.storage_days ?? 0} storage day{(preview.storage_days ?? 0) === 1 ? '' : 's'})
                    </span>
                )}
            </div>
            <div className="grid gap-2">
                <div className="flex items-center justify-between gap-4"><span>Handling Fee:</span><span className="text-right font-medium">{formatAmount(preview.handling_fee)}</span></div>
                <div className="flex items-center justify-between gap-4"><span>Docs Fee:</span><span className="text-right font-medium">{formatAmount(preview.docs_fee)}</span></div>
                <div className="flex items-center justify-between gap-4">
                    <span>Storage Fee{gateStatus === 'OUT' ? ` (${preview.storage_days ?? 0} days × ${formatAmount(preview.storage_rate ?? 0)})` : ''}:</span>
                    <span className="text-right font-medium">{formatAmount(preview.storage_fee)}</span>
                </div>
            </div>
            <div className="mt-3 flex items-center justify-between gap-4 border-t border-blue-200 pt-3 text-base font-bold text-gray-900">
                <span>Total:</span><span className="text-right">{formatAmount(preview.total)}</span>
            </div>
        </div>
    );
}
