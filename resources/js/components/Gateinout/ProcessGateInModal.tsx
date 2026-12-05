import React, { useState, useEffect, useRef } from 'react';
import { usePage } from '@inertiajs/react';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { saveFieldHistory } from '@/components/CachedFieldHistory';
import { ModernButton } from '@/components/modern';
import { Printer, Calendar, FileText } from 'lucide-react';
import axios from 'axios';
import { colors } from '@/lib/colors';
import ContainerImagesStrip from '@/components/Gateinout/ContainerImagesStrip';
import DocsFeeModal from '@/components/Gateinout/DocsFeeModal';
import { DocsFeePreview } from '@/components/Gateinout/DocsFeeSummary';
import { ModernConfirmDialog } from '@/components/modern';

const getApiErrorMessage = (error: unknown, fallback: string): string => {
    const data = (error as { response?: { data?: { message?: unknown; errors?: Record<string, unknown> } } })?.response?.data;
    const firstValidationError = data?.errors && Object.values(data.errors)[0];
    if (Array.isArray(firstValidationError) && typeof firstValidationError[0] === 'string') return firstValidationError[0];
    if (typeof firstValidationError === 'string') return firstValidationError;
    if (Array.isArray(data?.message)) return typeof data.message[1] === 'string' ? data.message[1] : fallback;
    if (typeof data?.message === 'string') return data.message;
    return fallback;
};

const currentManufacturedYear = () => new Date().getFullYear();

const formatPhilippinePhone = (value: string): string => {
    let digits = value.replace(/\D/g, '');
    if (digits.startsWith('63')) digits = digits.slice(2);
    if (digits.startsWith('0')) digits = digits.slice(1);
    if (digits && digits[0] !== '9') return '';
    if (!digits) return '';
    const national = digits.slice(0, 10);
    const formatted = national.length <= 3 ? national : national.length <= 6
        ? `${national.slice(0, 3)}-${national.slice(3)}`
        : `${national.slice(0, 3)}-${national.slice(3, 6)}-${national.slice(6)}`;
    return `+63  ${formatted}`;
};

const formatManufacturedInput = (value: string, previousValue: string): string => {
    const digits = value.replace(/\D/g, '').slice(0, 6);
    if (!digits) return '';

    const monthDigits = digits.slice(0, 2);
    if (monthDigits.length === 2) {
        const month = Number(monthDigits);
        if (month < 1 || month > 12) return previousValue;
    }

    const yearDigits = digits.slice(2);
    if (yearDigits.length === 4) {
        const year = Number(yearDigits);
        if (year < 1900 || year > currentManufacturedYear()) return previousValue;
    }

    return yearDigits ? `${monthDigits}/${yearDigits}` : monthDigits;
};

interface ProcessGateInModalProps {
    open: boolean;
    onClose: () => void;
    record: {
        p_id: number;
        container_no: string;
        client_id: number;
        client_name: string;
        client_code?: string;
        plate_no?: string;
        phone_number?: string | null;
        hauler?: string;
        date_added?: string | null;
        date_completed?: string | null;
    } | null;
    statusOptions: Array<{ s_id: number; status: string }>;
    sizeTypeOptions: Array<{ s_id: number; size: string; type: string; iso_code?: string | null }>;
    loadOptions: Array<{ l_id: number; type: string }>;
    onSuccess: () => void;
    showError?: (message: string, title?: string) => void;
}

export default function ProcessGateInModal({
    open,
    onClose,
    record,
    statusOptions,
    sizeTypeOptions,
    loadOptions,
    onSuccess,
    showError,
}: ProcessGateInModalProps) {
    const [checkerName, setCheckerName] = useState('');
    const [isSubmitting, setIsSubmitting] = useState(false);
    const [showQueueConfirmation, setShowQueueConfirmation] = useState(false);
    const submitInProgressRef = useRef(false);
    const [defaultLoadId, setDefaultLoadId] = useState('');
    const [docsFeePreview, setDocsFeePreview] = useState<DocsFeePreview | null>(null);
    const [showDocsFeeModal, setShowDocsFeeModal] = useState(false);
    const initialFormData = {
        date_manufactured: '',
        status: '',
        sizetype: '',
        iso_code: '',
        class: '',
        vessel: '',
        voyage: '',
        checker: '',
        ex_consignee: '',
        load: '',
        plate_no: '',
        hauler: '',
        hauler_driver: '',
        license_no: '',
        location: '',
        chasis: '',
        contact_no: '',
        bill_of_lading: '',
        remarks: '',
    } as const;
    const [formData, setFormData] = useState(() => ({ ...initialFormData }));
    // use `showError` from parent page to ensure toast is rendered by page-level ToastContainer

    useEffect(() => {
        const emptyLoad = loadOptions.find((load) => load.type.toLowerCase() === 'empty');
        const loadId = emptyLoad?.l_id.toString() || '';
        setDefaultLoadId(loadId);
        if (open && loadId) {
            setFormData((previous) => ({ ...previous, load: loadId }));
        }
    }, [loadOptions, open]);

    useEffect(() => {
        // A modal instance must always start with a clean submission lock.
        submitInProgressRef.current = false;
        setIsSubmitting(false);
        if (open) {
            // reset to initial state each time modal opens
            setFormData({ ...initialFormData });
            setCheckerName(currentUserFullName || '');

            if (record) {
                // Clean plate_no and hauler: if contains "-", set as empty
                const cleanPlateNo = record.plate_no && record.plate_no.includes('-') ? '' : (record.plate_no || '');
                const cleanHauler = record.hauler && record.hauler.includes('-') ? '' : (record.hauler || '');

                // Pre-fill plate_no and hauler, then fetch details
                setFormData(prev => ({ ...initialFormData, plate_no: cleanPlateNo, hauler: cleanHauler, contact_no: formatPhilippinePhone(record.phone_number || ''), load: defaultLoadId }));
                fetchContainerDetails(record.container_no);
            }
        } else {
            // clear form when modal closes
            setFormData({ ...initialFormData });
            setCheckerName(currentUserFullName || '');
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [record, open]);

    const fetchContainerDetails = async (containerNo: string) => {
        try {
            const response = await axios.get(`/api/gateinout/pre-inventory/${containerNo}`);
            if (response.data.success && response.data.data) {
                const data = response.data.data;
                setFormData(prev => ({
                    ...prev,
                    sizetype: data.sizetype_id ? data.sizetype_id.toString() : '',
                    iso_code: data.iso_code || '',
                    date_manufactured: data.date_mnfg ? formatDateForDisplay(data.date_mnfg) : '',
                    class: data.cnt_class || '',
                    status: data.cnt_status ? data.cnt_status.toString() : '',
                    contact_no: formatPhilippinePhone(data.phone_number || ''),
                    remarks: data.remarks || '',
                }));
                
                // Set checker name if available
                if (data.checker_name) {
                    setCheckerName(data.checker_name);
                } else {
                    setCheckerName(currentUserFullName || '');
                }
            } else {
            }
        } catch (error) {
            console.error('Error fetching container details:', error);
            setCheckerName(currentUserFullName || '');
        }
    };

    const page = usePage();
    const auth = (page.props as Record<string, any>).auth as { user?: { full_name?: string } };
    const currentUserFullName = auth?.user?.full_name || '';

    useEffect(() => {
        const sizeType = formData.sizetype;
        if (!open || !record?.client_id) {
            setDocsFeePreview(null);
            return;
        }

        void axios.get('/api/gateinout/docs-fee-preview', {
            params: {
                client_id: record.client_id,
                size_type: sizeType || undefined,
                gate_status: 'IN',
                container_no: record.container_no,
            },
        }).then((response) => {
            setDocsFeePreview(response.data?.success && response.data?.data?.is_exception ? response.data.data : null);
        }).catch(() => setDocsFeePreview(null));
    }, [open, record?.client_id, record?.container_no, formData.sizetype]);

    const formatDateForDisplay = (dateStr: string): string => {
        if (!dateStr) return '';
        try {
            const date = new Date(dateStr);
            // Check if date is valid
            if (isNaN(date.getTime())) return '';
            
            const month = String(date.getMonth() + 1).padStart(2, '0');
            const year = date.getFullYear();
            
            // Additional validation: year should be reasonable (not 0 or invalid)
            if (year === 0 || isNaN(year) || isNaN(month)) return '';
            
            return `${month}/${year}`;
        } catch {
            return '';
        }
    };

    const handleSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        
        // Validation: All dropdowns must have selected option, all inputs must not be null
        if (!record) return;
        
        // Validate container number length
        if (record.container_no.length !== 11) {
            (showError ? showError('Container number must be exactly 11 characters') : alert('Container number must be exactly 11 characters'));
            return;
        }
        
        // Validate all dropdowns are selected
        if (!formData.status) {
            (showError ? showError('Please select a Status') : alert('Please select a Status'));
            return;
        }
        if (!formData.sizetype) {
            (showError ? showError('Please select Size/Type') : alert('Please select Size/Type'));
            return;
        }
        if (!formData.load) {
            (showError ? showError('Please select Load type') : alert('Please select Load type'));
            return;
        }
        if (!formData.class) {
            (showError ? showError('Please select Class') : alert('Please select Class'));
            return;
        }

        const manufacturedDateMatch = /^(0[1-9]|1[0-2])\/(\d{4})$/.exec(formData.date_manufactured);
        const currentYear = new Date().getFullYear();
        const manufacturedYear = manufacturedDateMatch ? Number(manufacturedDateMatch[2]) : NaN;
        if (!manufacturedDateMatch || manufacturedYear < 1900 || manufacturedYear > currentYear) {
            (showError ? showError(`Date Manufactured must use MM/YYYY with a month from 01 to 12 and a year from 1900 to ${currentYear}`) : alert(`Date Manufactured must use MM/YYYY with a month from 01 to 12 and a year from 1900 to ${currentYear}`));
            return;
        }
        
        // Validate all required inputs are not empty
        const requiredFields = [
            { field: 'date_manufactured', label: 'Date Manufactured' },
            { field: 'iso_code', label: 'ISO Code' },
            { field: 'vessel', label: 'Vessel' },
            { field: 'voyage', label: 'Voyage' },
            { field: 'ex_consignee', label: 'Ex-Consignee' },
            { field: 'plate_no', label: 'Plate No.' },
            { field: 'hauler', label: 'Hauler' },
            { field: 'hauler_driver', label: 'Hauler Driver' },
            { field: 'license_no', label: 'License No.' },
            { field: 'location', label: 'Location' },
            { field: 'chasis', label: 'Chasis' },
            { field: 'contact_no', label: 'Contact No.' },
            { field: 'bill_of_lading', label: 'Bill of Lading' },
            { field: 'remarks', label: 'Remarks' },
        ];
        
        for (const { field, label } of requiredFields) {
            if (!formData[field as keyof typeof formData] || formData[field as keyof typeof formData].toString().trim() === '') {
                (showError ? showError(`Please fill in ${label}`) : alert(`Please fill in ${label}`));
                return;
            }
        }
        if (!/^\+639\d{9}$/.test(formData.contact_no.replace(/[\s-]/g, ''))) {
            (showError ? showError('Contact No. must use +63  9XX-XXX-XXXX format.') : alert('Contact No. must use +63  9XX-XXX-XXXX format.'));
            return;
        }
        
        await handleConfirm();
    };

    const handleConfirm = async (queueConfirmed = false) => {
        if (!record) return;
        // Keep the ref guard for rapid double-clicks; it runs synchronously
        // before React has a chance to re-render the disabled button.
        if (submitInProgressRef.current) return;
        submitInProgressRef.current = true;
        setIsSubmitting(true);
        
        try {
            // Convert mm/yyyy to yyyy-mm-01 format for database
            let dateForDB = formData.date_manufactured;
            if (formData.date_manufactured && formData.date_manufactured.length === 7 && formData.date_manufactured[2] === '/') {
                const month = formData.date_manufactured.slice(0, 2);
                const year = formData.date_manufactured.slice(3);
                dateForDB = `${year}-${month}-01`;
            }
            
            // Determine checker: prefer existing checkerName from mobile; fallback to current user's full name
            const checkerToSave = checkerName && checkerName.trim() ? checkerName : currentUserFullName;
            // Update displayed checker name so UI reflects fallback
            if (!checkerName || !checkerName.trim()) setCheckerName(checkerToSave);

            const response = await axios.post('/api/gateinout/process-in', {
                p_id: record.p_id,
                container_no: record.container_no,
                client_id: record.client_id,
                date_mnfg: dateForDB,
                cnt_status: parseInt(formData.status),
                size_type: parseInt(formData.sizetype),
                iso_code: formData.iso_code.toUpperCase(),
                cnt_class: formData.class,
                vessel: formData.vessel.toUpperCase(),
                voyage: formData.voyage.toUpperCase(),
                ex_consignee: formData.ex_consignee.toUpperCase(),
                load_type: parseInt(formData.load),
                plate_no: formData.plate_no.toUpperCase(),
                hauler: formData.hauler.toUpperCase(),
                hauler_driver: formData.hauler_driver.toUpperCase(),
                license_no: formData.license_no.toUpperCase(),
                location: formData.location.toUpperCase(),
                chasis: formData.chasis.toUpperCase(),
                contact_no: formData.contact_no.replace(/[\s-]/g, ''),
                bol: formData.bill_of_lading.toUpperCase(),
                remarks: formData.remarks.toUpperCase(),
                checker: checkerToSave,
                queue_confirmed: queueConfirmed,
            });

            if (response.data.success) {
                // 🖨️ AUTO-PRINT: Open print window (EXACT LEGACY BEHAVIOR)
                saveFieldHistory({
                    'gateinout.iso_code': formData.iso_code,
                    'gateinout.vessel': formData.vessel,
                    'gateinout.voyage': formData.voyage,
                    'gateinout.ex_consignee': formData.ex_consignee,
                    'gateinout.plate_no': formData.plate_no,
                    'gateinout.hauler': formData.hauler,
                    'gateinout.hauler_driver': formData.hauler_driver,
                    'gateinout.license_no': formData.license_no,
                    'gateinout.location': formData.location,
                    'gateinout.chasis': formData.chasis,
                    'gateinout.contact_no': formData.contact_no,
                    'gateinout.bill_of_lading': formData.bill_of_lading,
                });
                const inventoryId = response.data.inventory_id;
                const printUrl = `/api/gateinout/print-gate-pass/${inventoryId}?status=IN`;
                window.open(printUrl, '_blank', 'width=1280,height=800');
                
                onSuccess();
                onClose();
            }
        } catch (error: unknown) {
            const axiosError = error as { response?: { status?: number; data?: { queue_confirmation_required?: boolean; message?: string } } };
            console.error('Process Gate IN request failed', error);
            if (axiosError.response?.status === 409 && axiosError.response.data?.queue_confirmation_required && !queueConfirmed) {
                submitInProgressRef.current = false;
                setIsSubmitting(false);
                setShowQueueConfirmation(true);
                return;
            }
            const message = getApiErrorMessage(error, 'Failed to process Gate IN');
            (showError ? showError(message) : alert(message));
        } finally {
            submitInProgressRef.current = false;
            setIsSubmitting(false);
        }
    };

    const handleEnterToNextField = (e: React.KeyboardEvent<HTMLElement>) => {
        if (e.key !== 'Enter' || e.defaultPrevented || e.target instanceof HTMLTextAreaElement) return;
        if (e.target instanceof HTMLButtonElement) return;

        e.preventDefault();
        if ((e.target as HTMLElement).getAttribute('data-field') === 'bill_of_lading') {
            (e.currentTarget.querySelector('[data-field="remarks"]') as HTMLElement | null)?.focus();
            return;
        }

        const currentField = (e.target as HTMLElement).closest<HTMLElement>('input, select, button, [tabindex]');
        const fields = Array.from(e.currentTarget.querySelectorAll<HTMLElement>(
            'input:not([disabled]), select:not([disabled]), button:not([disabled]), [tabindex]:not([tabindex="-1"])',
        ));
        const currentIndex = currentField ? fields.indexOf(currentField) : -1;
        fields[currentIndex + 1]?.focus();
    };

    return (
        <>
            <Dialog open={open} onOpenChange={onClose}>
                <DialogContent
                    className="min-w-4xl max-h-[90vh] overflow-x-hidden overflow-y-auto"
                    onInteractOutside={(event) => event.preventDefault()}
                    onEscapeKeyDown={(event) => event.preventDefault()}
                >
                    <DialogHeader>
                        <DialogTitle className="text-2xl font-bold" style={{ color: colors.brand.primary }}>
                            Process Gate IN
                        </DialogTitle>
                        <DialogDescription>
                            Complete all required fields to process gate-in for {record?.container_no}
                        </DialogDescription>
                    </DialogHeader>
                    <form className="w-full min-w-0" onSubmit={handleSubmit} onKeyDown={handleEnterToNextField}>
                        <div className="grid grid-cols-3 gap-6 py-4">
                            {/* Column 1 */}
                            <div className="space-y-3">
                                <div>
                                    <Label>Container No.</Label>
                                    <Input value={record?.container_no || ''} disabled className="bg-gray-100" />
                                </div>
                                <div>
                                    <Label>Client</Label>
                                    <Input value={record?.client_name || ''} disabled className="bg-gray-100" />
                                </div>
                                <div>
                                    <Label>Checker</Label>
                                    <Input value={checkerName} disabled className="bg-gray-100" />
                                </div>
                                <div>
                                    <Label>Date Manufactured (mm/yyyy) <span className="text-red-500">*</span></Label>
                                    <div className="relative">
                                        <Input
                                            type="text"
                                            value={formData.date_manufactured}
                                            onChange={(e) => setFormData(prev => ({
                                                ...prev,
                                                date_manufactured: formatManufacturedInput(e.target.value, prev.date_manufactured),
                                            }))}
                                            className="pr-10"
                                            placeholder="mm/yyyy"
                                            maxLength="7"
                                        />
                                        <Calendar className="absolute right-3 top-1/2 -translate-y-1/2 w-4 h-4 text-gray-400 pointer-events-none" />
                                    </div>
                                </div>
                                <div>
                                    <Label>Status <span className="text-red-500">*</span></Label>
                                    <Select value={formData.status} onValueChange={(value) => setFormData({ ...formData, status: value })}>
                                        <SelectTrigger><SelectValue placeholder="Select status" /></SelectTrigger>
                                        <SelectContent>
                                            {statusOptions.map((opt) => (
                                                <SelectItem key={opt.s_id} value={opt.s_id.toString()}>{opt.status}</SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </div>
                                <div>
                                    <Label>Size/Type <span className="text-red-500">*</span></Label>
                                    <Select value={formData.sizetype} onValueChange={(value) => {
                                        const selected = sizeTypeOptions.find((option) => option.s_id.toString() === value);
                                        setFormData((prev) => ({
                                            ...prev,
                                            sizetype: value,
                                            iso_code: selected?.iso_code || '',
                                        }));
                                    }}>
                                        <SelectTrigger><SelectValue placeholder="Select size/type" /></SelectTrigger>
                                        <SelectContent>
                                            {sizeTypeOptions.map((opt) => (
                                                <SelectItem key={opt.s_id} value={opt.s_id.toString()}>{opt.size} {opt.type}</SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </div>
                                <div>
                                    <Label>ISO Code <span className="text-red-500">*</span></Label>
                                    <Input data-history-key="gateinout.iso_code" value={formData.iso_code} readOnly />
                                </div>
                                <div>
                                    <Label>Class <span className="text-red-500">*</span></Label>
                                    <Select value={formData.class} onValueChange={(value) => setFormData({ ...formData, class: value })}>
                                        <SelectTrigger><SelectValue placeholder="Select class" /></SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value="A">A</SelectItem>
                                            <SelectItem value="B">B</SelectItem>
                                            <SelectItem value="C">C</SelectItem>
                                        </SelectContent>
                                    </Select>
                                </div>
                            </div>

                            {/* Column 2 */}
                            <div className="space-y-3">
                                <div>
                                    <Label>Vessel <span className="text-red-500">*</span></Label>
                                    <Input data-history-key="gateinout.vessel" value={formData.vessel} onChange={(e) => setFormData({ ...formData, vessel: e.target.value.toUpperCase() })} />
                                </div>
                                <div>
                                    <Label>Voyage <span className="text-red-500">*</span></Label>
                                    <Input data-history-key="gateinout.voyage" value={formData.voyage} onChange={(e) => setFormData({ ...formData, voyage: e.target.value.toUpperCase() })} />
                                </div>
                                <div>
                                    <Label>Ex-Consignee <span className="text-red-500">*</span></Label>
                                    <Input data-history-key="gateinout.ex_consignee" value={formData.ex_consignee} onChange={(e) => setFormData({ ...formData, ex_consignee: e.target.value.toUpperCase() })} />
                                </div>
                                <div>
                                    <Label>Load <span className="text-red-500">*</span></Label>
                                    <Select value={formData.load} onValueChange={(value) => setFormData({ ...formData, load: value })}>
                                        <SelectTrigger><SelectValue placeholder="Select load" /></SelectTrigger>
                                        <SelectContent>
                                            {loadOptions.map((opt) => (
                                                <SelectItem key={opt.l_id} value={opt.l_id.toString()}>{opt.type}</SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </div>
                                <div>
                                    <Label>Plate No. <span className="text-red-500">*</span></Label>
                                    <Input
                                        data-history-key="gateinout.plate_no"
                                        value={formData.plate_no}
                                        onChange={(e) => setFormData({ ...formData, plate_no: e.target.value.toUpperCase() })}
                                        aria-label="Plate No."
                                    />
                                </div>
                                <div className="relative top-2">
                                    <div className="flex items-center justify-between gap-2"><Label>Hauler <span className="text-red-500">*</span></Label><span className="text-xs text-gray-500">EX: NJM, GOLINK, AIT, MMLRR</span></div>
                                    <Input data-history-key="gateinout.hauler" value={formData.hauler} onChange={(e) => setFormData({ ...formData, hauler: e.target.value.toUpperCase() })} />
                                </div>
                                <div className="relative top-2">
                                    <Label>Hauler Driver <span className="text-red-500">*</span></Label>
                                    <Input data-history-key="gateinout.hauler_driver" value={formData.hauler_driver} onChange={(e) => setFormData({ ...formData, hauler_driver: e.target.value.toUpperCase() })} />
                                </div>
                                <div className="relative top-2">
                                    <Label>License No. <span className="text-red-500">*</span></Label>
                                    <Input data-history-key="gateinout.license_no" value={formData.license_no} onChange={(e) => setFormData({ ...formData, license_no: e.target.value.toUpperCase() })} />
                                </div>
                            </div>

                            {/* Column 3 */}
                            <div className="space-y-3">
                                <div>
                                    <Label>Location <span className="text-red-500">*</span></Label>
                                    <Input data-history-key="gateinout.location" value={formData.location} onChange={(e) => setFormData({ ...formData, location: e.target.value.toUpperCase() })} />
                                </div>
                                <div>
                                    <Label>Chasis <span className="text-red-500">*</span></Label>
                                    <Input data-history-key="gateinout.chasis" value={formData.chasis} onChange={(e) => setFormData({ ...formData, chasis: e.target.value.toUpperCase() })} />
                                </div>
                                <div>
                                    <Label>Contact No. <span className="text-red-500">*</span></Label>
                                    <Input data-history-key="gateinout.contact_no" value={formData.contact_no || '+63  '} maxLength={17} placeholder="+63  9XX-XXX-XXXX" onChange={(e) => setFormData({ ...formData, contact_no: formatPhilippinePhone(e.target.value) })} />
                                </div>
                                <div>
                                    <Label>Bill of Lading <span className="text-red-500">*</span></Label>
                                    <Input data-history-key="gateinout.bill_of_lading" data-field="bill_of_lading" data-history-enter-next="true" value={formData.bill_of_lading} onChange={(e) => setFormData({ ...formData, bill_of_lading: e.target.value.toUpperCase() })} />
                                </div>
                                <div>
                                    <Label>Remarks <span className="text-red-500">*</span></Label>
                                    <Textarea
                                        data-field="remarks"
                                        value={formData.remarks}
                                        onChange={(e) => setFormData({ ...formData, remarks: e.target.value.toUpperCase() })}
                                        className="min-h-[80px]"
                                    />
                                </div>
                            </div>
                        </div>

                    <ContainerImagesStrip
                        open={open}
                        containerNo={record?.container_no}
                        dateAdded={record?.date_added}
                        dateCompleted={record?.date_completed}
                        gateStatus="IN"
                    />

                    <DialogFooter className="gap-2">
                            <ModernButton type="button" variant="toggle" onClick={onClose}>
                                Cancel
                            </ModernButton>
                            {docsFeePreview?.is_exception && (
                                <ModernButton type="button" variant="primary" onClick={() => setShowDocsFeeModal(true)}>
                                    <FileText className="h-4 w-4" />
                                    Fee
                                </ModernButton>
                            )}
                            <ModernButton type="submit" variant="add" disabled={isSubmitting}>
                                <Printer className="w-4 h-4" />
                                {isSubmitting ? 'Saving...' : 'Save & Print'}
                            </ModernButton>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            <DocsFeeModal
                open={showDocsFeeModal}
                onClose={() => setShowDocsFeeModal(false)}
                gateStatus="IN"
                preview={docsFeePreview}
                clientCode={record?.client_code}
                containerNo={record?.container_no}
            />

            <ModernConfirmDialog
                open={showQueueConfirmation}
                onOpenChange={setShowQueueConfirmation}
                onConfirm={() => handleConfirm(true)}
                title="Queue Confirmation"
                description="This record is currently waiting in the queue and is not serving. Continue to complete the queue?"
                confirmText="Continue"
                type="warning"
            />

        </>
    );
}
