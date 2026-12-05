import React from 'react';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import DocsFeeSummary, { DocsFeePreview } from '@/components/Gateinout/DocsFeeSummary';

interface DocsFeeModalProps {
    open: boolean;
    onClose: () => void;
    gateStatus: 'IN' | 'OUT';
    preview: DocsFeePreview | null;
    clientCode?: string;
    containerNo?: string;
}

export default function DocsFeeModal({ open, onClose, gateStatus, preview, clientCode, containerNo }: DocsFeeModalProps) {
    return (
        <Dialog open={open} onOpenChange={(nextOpen) => !nextOpen && onClose()}>
            <DialogContent className="z-[70] max-w-md" overlayClassName="bg-transparent pointer-events-none">
                <DialogHeader>
                    <DialogTitle>{clientCode || 'Client'} - Docs Fee Computation</DialogTitle>
                    <DialogDescription>
                        Container No.: <span className="font-medium text-gray-900">{containerNo || 'N/A'}</span>
                    </DialogDescription>
                </DialogHeader>

                {preview?.is_exception && preview.needs_size ? (
                    <div className="rounded-md border border-amber-200 bg-amber-50 p-4 text-sm text-amber-800">
                        Select a Size/Type in the process form to calculate the Docs Fee.
                    </div>
                ) : preview?.is_exception ? (
                    <DocsFeeSummary gateStatus={gateStatus} preview={preview} />
                ) : (
                    <div className="rounded-md border border-gray-200 bg-gray-50 p-4 text-sm text-gray-600">
                        This client is not configured as a Docs Fee exception.
                    </div>
                )}
            </DialogContent>
        </Dialog>
    );
}
