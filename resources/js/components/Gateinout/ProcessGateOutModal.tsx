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
import { Printer, Search, FileText } from 'lucide-react';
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

const parseRemainingContainerList = (value: unknown): string[] => {
    if (Array.isArray(value)) return value.map(String).map((container) => container.replace(/\s+/g, '').toUpperCase()).filter(Boolean);
    const text = String(value ?? '');
    try {
        const parsed = JSON.parse(text) as unknown;
        if (Array.isArray(parsed)) {
            return parsed.flatMap((mapping) => {
                if (!mapping || typeof mapping !== 'object') return [];
                const containers = (mapping as { containers?: unknown }).containers;
                return Array.isArray(containers)
                    ? containers.map(String).map((container) => container.replace(/\s+/g, '').toUpperCase()).filter(Boolean)
                    : [];
            });
        }
    } catch {
        // Legacy comma-separated booking lists are supported below.
    }
    return text.split(',').map((container) => container.replace(/\s+/g, '').toUpperCase()).filter(Boolean);
};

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

interface ProcessGateOutModalProps {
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
        size_type_id?: number;
        size_type_display?: string;
        iso_code?: string;
    } | null;
    statusOptions: Array<{ s_id: number; status: string }>;
    sizeTypeOptions: Array<{ s_id: number; size: string; type: string }>;
    loadOptions: Array<{ l_id: number; type: string }>;
    onSuccess: () => void;
    showError?: (message: string, title?: string) => void;
}

interface ContainerOption {
    i_id: number;
    container_no: string;
    client_name: string;
    client_id: number;
    size_type: string;
    sizetype_id: number;
    iso_code: string;
    location: string;
    plate_no: string;
    hauler: string;
    shipper: string;
    days_in_yard: number;
}

export default function ProcessGateOutModal({
    open,
    onClose,
    record,
    statusOptions,
    sizeTypeOptions,
    loadOptions,
    onSuccess,
    showError,
}: ProcessGateOutModalProps) {
    const [containerOptions, setContainerOptions] = useState<ContainerOption[]>([]);
    const [showDropdown, setShowDropdown] = useState(false);
    const [searchTerm, setSearchTerm] = useState('');
    const [containerHighlightIndex, setContainerHighlightIndex] = useState(-1);
    const suppressContainerResultsRef = useRef(false);
    const [isContainerSelected, setIsContainerSelected] = useState(false);
    const [checkerName, setCheckerName] = useState('');
    const [isSubmitting, setIsSubmitting] = useState(false);
    const [showQueueConfirmation, setShowQueueConfirmation] = useState(false);
    const submitInProgressRef = useRef(false);
    
    const initialFormData = {
        container_no: '',
        client_id: 0,
        client_name: '',
        size_type: 0,
        size_type_display: '',
        iso_code: '',
        plate_no: '',
        hauler: '',
        shipper: '',
        status: '',
        vessel: '',
        voyage: '',
        hauler_driver: '',
        license_no: '',
        checker: '',
        location: '',
        load: '', // Will be set to 'Empty' l_id once options load
        chasis: '',
        contact_no: '',
        booking: '',
        seal_no: '',
        approval_remarks: '', // Readonly remarks from inventory approval_notes
        gate_in_remarks: '', // Readonly remarks from inventory
        remarks: '', // Editable remarks for user input
        save_and_book: 'YES_COUNT',
    } as const;
    const [formData, setFormData] = useState(() => ({ ...initialFormData }));
    // showError will be provided by parent page to ensure toast uses page-level container

    const [bookingOptions, setBookingOptions] = useState<Array<{ book_no: string }>>([]);
    const [selectedBookingSlots, setSelectedBookingSlots] = useState<Record<string, number>>({});
    const [selectedBookingRemainingList, setSelectedBookingRemainingList] = useState<string[]>([]);
    const [showBookingDropdown, setShowBookingDropdown] = useState(false);
    const [bookingSearchTerm, setBookingSearchTerm] = useState('');
    const [bookingHighlightIndex, setBookingHighlightIndex] = useState(-1);
    const [defaultStatusId, setDefaultStatusId] = useState<string>('');
    const [defaultLoadId, setDefaultLoadId] = useState<string>('');
    const [docsFeePreview, setDocsFeePreview] = useState<DocsFeePreview | null>(null);
    const [showDocsFeeModal, setShowDocsFeeModal] = useState(false);

    // Set default status to AVL when statusOptions are loaded
    useEffect(() => {
        if (statusOptions && statusOptions.length > 0) {
            const avlStatus = statusOptions.find(s => s.status === 'AVL');
            if (avlStatus) {
                setDefaultStatusId(avlStatus.s_id.toString());
            }
        }
    }, [statusOptions]);

    // Set default load to 'Empty' when loadOptions are loaded
    useEffect(() => {
        if (loadOptions && loadOptions.length > 0) {
            const emptyLoad = loadOptions.find((l: any) => l.type === 'Empty');
            if (emptyLoad) {
                setDefaultLoadId(emptyLoad.l_id.toString());
                setFormData(prev => ({
                    ...prev,
                    load: emptyLoad.l_id.toString()
                }));
            }
        }
    }, [loadOptions]);

    const page = usePage();
    const auth = (page.props as Record<string, any>).auth as { user?: { full_name?: string } };
    const currentUserFullName = auth?.user?.full_name || '';

    useEffect(() => {
        if (!open || !isContainerSelected || !formData.client_id || !formData.container_no) {
            setDocsFeePreview(null);
            return;
        }

        void axios.get('/api/gateinout/docs-fee-preview', {
            params: {
                client_id: formData.client_id,
                size_type: formData.size_type || undefined,
                gate_status: 'OUT',
                container_no: formData.container_no,
            },
        }).then((response) => {
            setDocsFeePreview(response.data?.success && response.data?.data?.is_exception ? response.data.data : null);
        }).catch(() => setDocsFeePreview(null));
    }, [open, isContainerSelected, formData.client_id, formData.size_type, formData.container_no]);

    // Fetch available containers on mount and when search term changes
    useEffect(() => {
        if (open && searchTerm.length >= 1 && !suppressContainerResultsRef.current) {
            fetchAvailableContainers(searchTerm);
        }
    }, [open, searchTerm]);

    // Initialize with pre-gate data and fetch container details if exists
    useEffect(() => {
        // A modal instance must always start with a clean submission lock.
        submitInProgressRef.current = false;
        setIsSubmitting(false);
        if (open) {
            // reset form each time modal opens
            setFormData({ ...initialFormData });
            setSearchTerm('');
            setShowDropdown(false);
            suppressContainerResultsRef.current = false;
            setCheckerName(currentUserFullName || '');
            setIsContainerSelected(false);

            if (record) {
                const cleanedPlateNo = record.plate_no || '';
                const cleanedHauler = record.hauler || '';
                setFormData(prev => ({
                    ...initialFormData,
                    client_id: record.client_id || 0,
                    client_name: record.client_name || '',
                    size_type: record.size_type_id || 0,
                    size_type_display: record.size_type_display || '',
                    iso_code: record.iso_code || '',
                    plate_no: cleanedPlateNo,
                    hauler: cleanedHauler,
                    contact_no: formatPhilippinePhone(record.phone_number || ''),
                    status: '',
                    load: defaultLoadId,
                }));

                void fetchPreInventoryFallback(record.container_no).then((preInventory) => {
                    if (preInventory?.phone_number) {
                        setFormData(prev => ({ ...prev, contact_no: formatPhilippinePhone(preInventory.phone_number) }));
                    }
                });

                // If record already has a container_no (selected by mobile/pre-inventory),
                // strictly load data from pre-inventory DB and use its cnt_status.
                if (record.container_no && record.container_no.trim() !== '') {
                    setSearchTerm(record.container_no);
                    fetchPreInventoryAndPopulate(record.container_no);
                }
            }
        } else {
            // clear on close
            setFormData({ ...initialFormData });
            setCheckerName(currentUserFullName || '');
            setSearchTerm('');
            setShowDropdown(false);
            suppressContainerResultsRef.current = false;
            setIsContainerSelected(false);
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open, record, defaultStatusId, defaultLoadId]);

    // Fetch container details when container already exists in pre_inventory
    const fetchContainerDetailsOnInit = async (containerNo: string) => {
        try {
            const response = await axios.get('/api/mobile/gateinout/container-details', {
                params: {
                    container_no: containerNo,
                    gate_status: 'OUT',
                }
            });

            if (response.data.success) {
                const data = response.data.data;
                // Look up size_type display from sizeTypeOptions using sizetype_id
                const sizeTypeObj = sizeTypeOptions.find(st => st.s_id === data.sizetype_id);
                const sizeTypeDisplay = sizeTypeObj ? `${sizeTypeObj.size}${sizeTypeObj.type}` : '';
                
                setFormData(prev => ({
                    ...prev,
                    container_no: data.container_no,
                    client_id: data.client_id,
                    client_name: data.client_name,
                    size_type: data.sizetype_id,
                    size_type_display: sizeTypeDisplay,
                    iso_code: data.iso_code || '',
                    plate_no: record?.plate_no || data.plate_no || '',
                    contact_no: formatPhilippinePhone(record?.phone_number || ''),
                    hauler: record?.hauler || data.hauler || '',
                    approval_remarks: data.approval_notes || '',
                    gate_in_remarks: data.remarks || '',
                    remarks: data.pre_inventory_remarks || '',
                    // Prefer mobile API cnt_status; if missing, try pre-inventory fallback below
                    status: data.cnt_status ? String(data.cnt_status) : defaultStatusId,
                    load: defaultLoadId,
                }));
                
                // Set checker name if available from API
                if (data.checker_name) {
                    setCheckerName(data.checker_name);
                } else if (data.checker_id) {
                    try {
                        const checkerResponse = await axios.get(`/api/users/${data.checker_id}`);
                        if (checkerResponse.data.success) {
                            setCheckerName(checkerResponse.data.data.full_name || 'Unknown');
                        } else {
                            setCheckerName(currentUserFullName || '');
                        }
                    } catch (checkerError) {
                        console.error('Failed to fetch checker name:', checkerError);
                        setCheckerName('');
                    }
                } else {
                    setCheckerName(currentUserFullName || '');
                }
                
                // If mobile API did not include cnt_status, attempt pre-inventory fallback
                if (!data.cnt_status) {
                    const pre = await fetchPreInventoryFallback(containerNo);
                    if (pre && pre.cnt_status) {
                        setFormData(prev => ({ ...prev, status: String(pre.cnt_status) }));
                    } else {
                        // If pre-inventory also lacks cnt_status, fetch from inventory table
                        const invStatus = await fetchInventoryStatus(containerNo);
                        if (invStatus) setFormData(prev => ({ ...prev, status: String(invStatus) }));
                        else setFormData(prev => ({ ...prev, status: '' }));
                    }
                }

                setIsContainerSelected(true);
                setShowDropdown(false);
            }
        } catch (error) {
            console.error('Failed to fetch container details:', error);
            // On error fetching mobile API, try pre-inventory fallback to populate status/checker
            const pre = await fetchPreInventoryFallback(containerNo);
            if (pre) {
                const sizeTypeObj = sizeTypeOptions.find(st => st.s_id === pre.sizetype_id);
                const sizeTypeDisplay = sizeTypeObj ? `${sizeTypeObj.size}${sizeTypeObj.type}` : '';
                setFormData(prev => ({
                    ...prev,
                    container_no: pre.container_no || containerNo,
                    client_id: pre.client_id || 0,
                    client_name: pre.client_name || '',
                    size_type: pre.sizetype_id || 0,
                    size_type_display: sizeTypeDisplay,
                    iso_code: pre.iso_code || '',
                    plate_no: record?.plate_no || pre.plate_no || '',
                    hauler: record?.hauler || pre.hauler || '',
                    contact_no: formatPhilippinePhone(record?.phone_number || pre.phone_number || ''),
                    approval_remarks: pre.approval_notes || '',
                    gate_in_remarks: pre.inventory_remarks || '',
                    remarks: pre.remarks || '',
                    status: pre.cnt_status ? String(pre.cnt_status) : defaultStatusId,
                    load: defaultLoadId,
                }));

                if (pre.checker_name) {
                    setCheckerName(pre.checker_name);
                } else if (pre.checker_id) {
                    try {
                        const checkerResponse = await axios.get(`/api/users/${pre.checker_id}`);
                        if (checkerResponse.data.success) {
                            setCheckerName(checkerResponse.data.data.full_name || 'Unknown');
                        } else {
                            setCheckerName(currentUserFullName || '');
                        }
                    } catch (checkerError) {
                        console.error('Failed to fetch checker name:', checkerError);
                        setCheckerName(currentUserFullName || '');
                    }
                } else {
                    setCheckerName(currentUserFullName || '');
                }
                setIsContainerSelected(true);
            } else {
                setCheckerName(currentUserFullName || '');
            }
        }
    };

    // Strictly fetch pre-inventory (DB) and populate form; do NOT fallback to AVL.
    const fetchPreInventoryAndPopulate = async (containerNo: string) => {
        try {
            const res = await axios.get(`/api/gateinout/pre-inventory/${containerNo}`);
            if (res.data.success && res.data.data) {
                const pre = res.data.data;
                const sizeTypeObj = sizeTypeOptions.find(st => st.s_id === pre.sizetype_id);
                const sizeTypeDisplay = sizeTypeObj ? `${sizeTypeObj.size}${sizeTypeObj.type}` : '';

                // If pre-inventory exists but lacks cnt_status, try inventory table for status
                let resolvedStatus = pre.cnt_status ? String(pre.cnt_status) : '';
                if (!resolvedStatus) {
                    const invStatus = await fetchInventoryStatus(containerNo);
                    if (invStatus) resolvedStatus = String(invStatus);
                }

                setFormData(prev => ({
                    ...prev,
                    container_no: pre.container_no || containerNo,
                    client_id: pre.client_id || 0,
                    client_name: pre.client_name || '',
                    size_type: pre.sizetype_id || 0,
                    size_type_display: sizeTypeDisplay,
                    iso_code: pre.iso_code || '',
                    plate_no: record?.plate_no || pre.plate_no || '',
                    hauler: record?.hauler || pre.hauler || '',
                    approval_remarks: pre.approval_notes || '',
                    gate_in_remarks: pre.inventory_remarks || '',
                    remarks: pre.remarks || '',
                    // Use resolved status (pre-inventory cnt_status or inventory.table container_status)
                    status: resolvedStatus,
                    load: defaultLoadId,
                }));

                if (pre.checker_name) {
                    setCheckerName(pre.checker_name);
                } else if (pre.checker_id) {
                    try {
                        const checkerResponse = await axios.get(`/api/users/${pre.checker_id}`);
                        if (checkerResponse.data.success) {
                            setCheckerName(checkerResponse.data.data.full_name || 'Unknown');
                        } else {
                            setCheckerName(currentUserFullName || '');
                        }
                    } catch (checkerError) {
                        console.error('Failed to fetch checker name:', checkerError);
                        setCheckerName(currentUserFullName || '');
                    }
                } else {
                    setCheckerName(currentUserFullName || '');
                }

                setIsContainerSelected(true);
                setShowDropdown(false);
            } else {
                // No pre-inventory record found; keep status empty and do not fallback to AVL
                setFormData(prev => ({ ...prev, status: '' }));
                setCheckerName(currentUserFullName || '');
            }
        } catch (err) {
            console.error('Failed to fetch pre-inventory for init:', err);
            setFormData(prev => ({ ...prev, status: '' }));
            setCheckerName(currentUserFullName || '');
        }
    };

    // Helper: fetch pre-inventory details (from DB) as fallback when mobile API has no data
    const fetchPreInventoryFallback = async (containerNo: string) => {
        try {
            const preRes = await axios.get(`/api/gateinout/pre-inventory/${containerNo}`);
            if (preRes.data.success && preRes.data.data) {
                return preRes.data.data;
            }
        } catch (err) {
            console.error('Failed to fetch pre-inventory fallback:', err);
        }
        return null;
    };

    // Helper: fetch inventory record (from inventory table) to get container_status id
    const fetchInventoryStatus = async (containerNo: string) => {
        // Use POST /api/inventory/search by container number to get authoritative container_status
        try {
            const payload = { container_no: containerNo, gate_status: 'CURRENTLY' };
            const searchRes = await axios.post('/api/inventory/search', payload);
            if (searchRes.data.success && Array.isArray(searchRes.data.data) && searchRes.data.data.length > 0) {
                const rec = searchRes.data.data[0];
                if (rec.container_status_id) return rec.container_status_id;
                if (rec.container_status) return rec.container_status;
            }
        } catch (err) {
            console.error('Failed to fetch inventory status via search:', err);
        }

        return null;
    };



    const fetchAvailableContainers = async (search: string) => {
        try {
            const response = await axios.get('/api/gateinout/available-containers', {
                params: { search }
            });
            if (response.data.success && !suppressContainerResultsRef.current) {
                setContainerOptions(response.data.data);
                setShowDropdown(true);
                setContainerHighlightIndex(response.data.data.length > 0 ? 0 : -1);
            }
        } catch (error) {
            console.error('Failed to fetch containers:', error);
        }
    };

    const handleContainerSearch = (value: string) => {
        suppressContainerResultsRef.current = false;
        setSearchTerm(value);
        setFormData(prev => ({ ...prev, container_no: value }));
        setContainerHighlightIndex(0);
        
        if (value.length >= 1) {
            setShowDropdown(true);
        } else {
            setShowDropdown(false);
        }
    };

    const handleContainerSelect = async (container: ContainerOption) => {
        suppressContainerResultsRef.current = true;
        setShowDropdown(false);
        setContainerHighlightIndex(-1);
        setSelectedBookingSlots({});
        setSelectedBookingRemainingList([]);
        // Validate the container first
        try {
            const response = await axios.post('/api/gateinout/validate-container', {
                container_no: container.container_no
            });

            if (response.data.success) {
                const data = response.data.data;
                
                // Prefer pre_inventory.cnt_status (if exists) as authoritative for status
                // Still fetch inventory/mobile details for approval remarks, gate_in_remarks, checker name, etc.
                let inventoryData: any = null;
                try {
                    const inventoryResponse = await axios.get('/api/mobile/gateinout/container-details', {
                        params: {
                            container_no: data.container_no,
                            gate_status: 'OUT',
                        }
                    });
                    if (inventoryResponse.data.success) {
                        inventoryData = inventoryResponse.data.data;
                    }
                } catch (inventoryError) {
                    console.error('Failed to fetch inventory details (mobile):', inventoryError);
                }

                // Lookup pre_inventory first
                const pre = await fetchPreInventoryFallback(data.container_no);

                // Determine status: prefer pre.cnt_status; if missing, use inventoryData.cnt_status; if still missing, use inventory search
                let resolvedStatus = '';
                if (pre && pre.cnt_status) {
                    resolvedStatus = String(pre.cnt_status);
                } else if (inventoryData && inventoryData.cnt_status) {
                    resolvedStatus = String(inventoryData.cnt_status);
                } else {
                    const invStatus = await fetchInventoryStatus(data.container_no);
                    if (invStatus) resolvedStatus = String(invStatus);
                }

                // Prepare size type display
                const sizeTypeId = (inventoryData && inventoryData.sizetype_id) || (pre && pre.sizetype_id) || 0;
                const sizeTypeObj = sizeTypeOptions.find(st => st.s_id === sizeTypeId);
                const sizeTypeDisplay = sizeTypeObj ? `${sizeTypeObj.size}${sizeTypeObj.type}` : '';

                setFormData({
                    container_no: data.container_no,
                    client_id: data.client_id,
                    client_name: data.client_name,
                    size_type: sizeTypeId,
                    size_type_display: sizeTypeDisplay,
                    iso_code: data.iso_code || '',
                    plate_no: record?.plate_no || data.plate_no || '',
                    hauler: record?.hauler || data.hauler || '',
                    shipper: '', // Will be filled from booking selection
                    // All editable fields empty - user must fill them (old system behavior)
                    status: resolvedStatus,
                    vessel: '',
                    voyage: '',
                    hauler_driver: '',
                    license_no: '',
                    checker: '',
                    location: '',
                    load: defaultLoadId, // Load defaults to 'Empty' l_id
                    chasis: '',
                    contact_no: formatPhilippinePhone(record?.phone_number || (pre && pre.phone_number) || ''),
                    booking: '',
                    seal_no: '',
                    approval_remarks: (inventoryData && inventoryData.approval_notes) || (pre && pre.approval_notes) || '',
                    gate_in_remarks: (inventoryData && inventoryData.remarks) || (pre && pre.inventory_remarks) || '',
                    remarks: (pre && pre.remarks) || (inventoryData && inventoryData.pre_inventory_remarks) || '',
        save_and_book: 'YES_COUNT',
                });

                // Set checker name preference: pre_inventory -> inventoryData -> current user
                if (pre && pre.checker_name) {
                    setCheckerName(pre.checker_name);
                } else if (pre && pre.checker_id) {
                    try {
                        const checkerResponse = await axios.get(`/api/users/${pre.checker_id}`);
                        if (checkerResponse.data.success) setCheckerName(checkerResponse.data.data.full_name || currentUserFullName || '');
                        else setCheckerName(currentUserFullName || '');
                    } catch (_) {
                        setCheckerName(currentUserFullName || '');
                    }
                } else if (inventoryData && inventoryData.checker_name) {
                    setCheckerName(inventoryData.checker_name);
                } else if (inventoryData && inventoryData.checker_id) {
                    try {
                        const checkerResponse = await axios.get(`/api/users/${inventoryData.checker_id}`);
                        if (checkerResponse.data.success) setCheckerName(checkerResponse.data.data.full_name || currentUserFullName || '');
                        else setCheckerName(currentUserFullName || '');
                    } catch (_) {
                        setCheckerName(currentUserFullName || '');
                    }
                } else {
                    setCheckerName(currentUserFullName || '');
                }
                // If status still not resolved, inform user
                if (!resolvedStatus || resolvedStatus === '') {
                    (showError ? showError('Container status not found in pre-inventory or inventory') : alert('Container status not found in pre-inventory or inventory'));
                    return;
                }
                
                setShowDropdown(false);
                setSearchTerm(container.container_no);
                setIsContainerSelected(true); // Enable other fields
            }
        } catch (error: unknown) {
            suppressContainerResultsRef.current = false;
            const err = error as { response?: { data?: { message?: string; hold_notes?: string } } };
            if (err.response?.data?.message) {
                (showError ? showError(err.response.data.message) : alert(err.response.data.message));
                if (err.response.data.hold_notes) {
                    (showError ? showError(`HOLD NOTES: ${err.response.data.hold_notes}`) : alert(`HOLD NOTES: ${err.response.data.hold_notes}`));
                }
            }
        }
    };

    const handleInputChange = (field: string, value: string | number) => {
        const uppercaseFields = ['vessel', 'voyage', 'hauler', 'hauler_driver', 'license_no', 'location', 'chasis', 'seal_no', 'remarks'];
        const nextValue = field === 'contact_no' && typeof value === 'string'
            ? formatPhilippinePhone(value)
            : typeof value === 'string' && uppercaseFields.includes(field) ? value.toUpperCase() : value;
        setFormData((prev) => ({ ...prev, [field]: nextValue }));
    };

    // Fetch bookings list for autocomplete
    const fetchBookingsList = async (search: string) => {
        if (!isContainerSelected || !formData.client_id) {
            return;
        }

        const selectedSize = sizeTypeOptions.find(
            (sizeType) => String(sizeType.s_id) === String(formData.size_type)
        )?.size;
        
        try {
            const response = await axios.post('/api/gateinout/get-bookings-list', {
                key: search,
                client_id: formData.client_id,
                container_size: selectedSize,
                container_no: formData.container_no,
            });
            
            if (response.data.success) {
                setBookingOptions(response.data.bookings || []);
                if ((response.data.bookings || []).length > 0) {
                    setShowBookingDropdown(true);
                    setBookingHighlightIndex(0);
                } else {
                    setBookingHighlightIndex(-1);
                }
            }
        } catch (error) {
            console.error('Failed to fetch bookings:', error);
            (showError ? showError('Error fetching bookings: ' + (error as any).response?.data?.message || 'Unknown error') : alert('Error fetching bookings: ' + (error as any).response?.data?.message || 'Unknown error'));
        }
    };

    // Fetch shipper when booking is selected
    const handleBookingSelect = async (bookingNo: string) => {
        try {
            const response = await axios.post('/api/gateinout/get-shipper', {
                booking_no: bookingNo,
                container_no: formData.container_no,
                client_id: formData.client_id,
                container_size: sizeTypeOptions.find(
                    (sizeType) => String(sizeType.s_id) === String(formData.size_type)
                )?.size,
            });
            
            if (response.data.success) {
                const selectedSize = sizeTypeOptions.find(
                    (sizeType) => String(sizeType.s_id) === String(formData.size_type)
                )?.size;
                const countAvailable = Number(response.data.available_slots?.[String(selectedSize)]) > 0;
                const remainingList = parseRemainingContainerList(response.data.remaining_container_list);
                const listAvailable = remainingList.includes(formData.container_no.replace(/\s+/g, '').toUpperCase());

                setFormData((prev) => ({
                    ...prev,
                    booking: bookingNo,
                    shipper: response.data.shipper || '',
                    // An active container-list match always takes priority over
                    // numeric REM, so the container-list deduction is forced.
                    save_and_book: listAvailable ? 'YES_LIST' : countAvailable ? 'YES_COUNT' : 'NO',
                }));
                setSelectedBookingSlots(response.data.available_slots || {});
                setSelectedBookingRemainingList(remainingList);
                setShowBookingDropdown(false);
                setBookingSearchTerm(bookingNo);
            } else {
                (showError ? showError(response.data.message || 'Booking not found or client mismatch') : alert(response.data.message || 'Booking not found or client mismatch'));
            }
        } catch (error: any) {
            (showError ? showError(error.response?.data?.message || 'Failed to get shipper') : alert(error.response?.data?.message || 'Failed to get shipper'));
        }
    };

    const handleConfirm = async (queueConfirmed = false) => {
        // Validation
        if (!formData.container_no || formData.container_no.trim() === '') {
            (showError ? showError('Please enter Container Number') : alert('Please enter Container Number'));
            return;
        }
        if (formData.container_no.length !== 11) {
            (showError ? showError('Container Number must be exactly 11 characters') : alert('Container Number must be exactly 11 characters'));
            return;
        }
        if (!formData.status || formData.status === '') {
            (showError ? showError('Please select Status') : alert('Please select Status'));
            return;
        }
        if (!formData.vessel || formData.vessel.trim() === '') {
            (showError ? showError('Please enter Vessel') : alert('Please enter Vessel'));
            return;
        }
        if (!formData.voyage || formData.voyage.trim() === '') {
            (showError ? showError('Please enter Voyage') : alert('Please enter Voyage'));
            return;
        }
        if (!formData.hauler || formData.hauler.trim() === '') {
            (showError ? showError('Please enter Hauler') : alert('Please enter Hauler'));
            return;
        }
        if (!formData.hauler_driver || formData.hauler_driver.trim() === '') {
            (showError ? showError('Please enter Hauler Driver') : alert('Please enter Hauler Driver'));
            return;
        }
        if (!formData.license_no || formData.license_no.trim() === '') {
            (showError ? showError('Please enter License Number') : alert('Please enter License Number'));
            return;
        }
        if (!checkerName || checkerName.trim() === '') {
            (showError ? showError('Checker information not available') : alert('Checker information not available'));
            return;
        }
        if (!formData.location || formData.location.trim() === '') {
            (showError ? showError('Please enter Location') : alert('Please enter Location'));
            return;
        }
        if (!formData.load || formData.load === '') {
            (showError ? showError('Please select Load type') : alert('Please select Load type'));
            return;
        }
        if (!formData.chasis || formData.chasis.trim() === '') {
            (showError ? showError('Please enter Chasis') : alert('Please enter Chasis'));
            return;
        }
        if (!formData.contact_no || formData.contact_no.trim() === '') {
            (showError ? showError('Please enter Contact No.') : alert('Please enter Contact No.'));
            return;
        }
        if (!/^\+639\d{9}$/.test(formData.contact_no.replace(/[\s-]/g, ''))) {
            (showError ? showError('Contact No. must use +63  9XX-XXX-XXXX format.') : alert('Contact No. must use +63  9XX-XXX-XXXX format.'));
            return;
        }
        if (!formData.booking || formData.booking.trim() === '') {
            (showError ? showError('Please enter Booking number') : alert('Please enter Booking number'));
            return;
        }
        if (!formData.shipper || formData.shipper.trim() === '') {
            (showError ? showError('Please select a booking first') : alert('Please select a booking first'));
            return;
        }
        if (!formData.seal_no || formData.seal_no.trim() === '') {
            (showError ? showError('Please enter Seal No.') : alert('Please enter Seal No.'));
            return;
        }
        if (!formData.remarks || formData.remarks.trim() === '') {
            (showError ? showError('Please enter Remarks') : alert('Please enter Remarks'));
            return;
        }
        if (!formData.save_and_book || formData.save_and_book === '') {
            (showError ? showError('Please select Deduct in Booking option') : alert('Please select Deduct in Booking option'));
            return;
        }

        // Keep the ref guard for rapid double-clicks; it runs synchronously
        // before React has a chance to re-render the disabled button.
        if (submitInProgressRef.current) return;
        submitInProgressRef.current = true;
        setIsSubmitting(true);

        try {
            // Determine checker: prefer checkerName (from inventory/mobile), fallback to current user's full name
            const checkerToSave = checkerName && checkerName.trim() ? checkerName : currentUserFullName;
            if (!checkerName || !checkerName.trim()) setCheckerName(checkerToSave);

            const response = await axios.post('/api/gateinout/process-out', {
                p_id: record?.p_id,
                container_no: formData.container_no,
                client_id: formData.client_id,
                container_status: parseInt(formData.status),
                size_type: formData.size_type,
                iso_code: formData.iso_code,
                vessel: formData.vessel.toUpperCase(),
                voyage: formData.voyage.toUpperCase(),
                plate_no: formData.plate_no.toUpperCase(),
                hauler: formData.hauler.toUpperCase(),
                hauler_driver: formData.hauler_driver.toUpperCase(),
                license_no: formData.license_no.toUpperCase(),
                checker: checkerToSave,
                location: formData.location.toUpperCase(),
                load_type: parseInt(formData.load),
                chasis: formData.chasis.toUpperCase(),
                contact_no: formData.contact_no.replace(/[\s-]/g, ''),
                shipper: formData.shipper,
                booking_no: formData.booking,
                seal_no: formData.seal_no.toUpperCase(),
                remarks: formData.remarks.toUpperCase(),
                save_and_book: formData.save_and_book,
                queue_confirmed: queueConfirmed,
            });

            if (response.data.success) {
                saveFieldHistory({
                    'gateinout.vessel': formData.vessel,
                    'gateinout.voyage': formData.voyage,
                    'gateinout.hauler': formData.hauler,
                    'gateinout.hauler_driver': formData.hauler_driver,
                    'gateinout.license_no': formData.license_no,
                    'gateinout.location': formData.location,
                    'gateinout.chasis': formData.chasis,
                    'gateinout.contact_no': formData.contact_no,
                    'gateinout.seal_no': formData.seal_no,
                });
                // Open print window
                window.open(
                    `/api/gateinout/print-gate-pass/${response.data.inventory_id}?status=OUT`,
                    '_blank',
                    'width=1280,height=800'
                );

                onSuccess();
                onClose();
            }
        } catch (error: any) {
            console.error('Process Gate OUT request failed', {
                status: error?.response?.status,
                url: error?.config?.url,
                response: error?.response?.data,
                message: error?.message,
            });
            if (error?.response?.status === 409 && error.response.data?.queue_confirmation_required && !queueConfirmed) {
                submitInProgressRef.current = false;
                setIsSubmitting(false);
                setShowQueueConfirmation(true);
                return;
            }
            const status = error?.response?.status;
            const message = getApiErrorMessage(error, status ? `Failed to process Gate OUT (HTTP ${status})` : 'Failed to process Gate OUT');
            (showError ? showError(message) : alert(message));
        } finally {
            submitInProgressRef.current = false;
            setIsSubmitting(false);
        }
    };

    const handleEnterToNextField = (e: React.KeyboardEvent<HTMLElement>) => {
        if (e.defaultPrevented || e.target instanceof HTMLTextAreaElement) return;
        if (e.target instanceof HTMLButtonElement) return;

        const target = e.target as HTMLElement;
        if ((e.key === 'Enter' || e.key === 'Tab') && target.dataset.field === 'seal_no') {
            e.preventDefault();
            (e.currentTarget.querySelector('[data-field="contact_no"]') as HTMLElement | null)?.focus();
            return;
        }

        if (e.key !== 'Enter') return;

        e.preventDefault();
        const currentField = (e.target as HTMLElement).closest<HTMLElement>('input, select, button, [tabindex]');
        const fields = Array.from(e.currentTarget.querySelectorAll<HTMLElement>(
            'input:not([disabled]), select:not([disabled]), button:not([disabled]), [tabindex]:not([tabindex="-1"])',
        ));
        const currentIndex = currentField ? fields.indexOf(currentField) : -1;
        fields[currentIndex + 1]?.focus();
    };

    if (!record) return null;

    return (
        <>
            <Dialog open={open} onOpenChange={onClose}>
                <DialogContent
                    className="min-w-4xl max-h-[90vh] overflow-x-hidden overflow-y-auto"
                    onKeyDown={handleEnterToNextField}
                    onInteractOutside={(event) => event.preventDefault()}
                    onEscapeKeyDown={(event) => event.preventDefault()}
                >
                    <DialogHeader>
                        <DialogTitle>Process Gate OUT</DialogTitle>
                        <DialogDescription>
                            Process container gate out for Plate No: {record.plate_no || 'N/A'}
                        </DialogDescription>
                    </DialogHeader>

                    <div className="grid grid-cols-3 gap-6">
                        {/* COLUMN 1: Container Search + Auto-filled Non-Editable */}
                        <div className="space-y-4">
                            {/* Container Number with Autocomplete */}
                            <div className="relative">
                                <Label>Container Number <span className="text-red-500">*</span></Label>
                                <div className="relative">
                                    <Input
                                        value={searchTerm}
                                        onChange={(e) => handleContainerSearch(e.target.value)}
                                        onKeyDown={(e) => {
                                            if (!showDropdown || containerOptions.length === 0) return;

                                            if (e.key === 'ArrowDown') {
                                                e.preventDefault();
                                                setContainerHighlightIndex((previous) => (previous + 1) % containerOptions.length);
                                            } else if (e.key === 'ArrowUp') {
                                                e.preventDefault();
                                                setContainerHighlightIndex((previous) => previous <= 0 ? containerOptions.length - 1 : previous - 1);
                                            } else if (e.key === 'Enter' && containerHighlightIndex >= 0) {
                                                e.preventDefault();
                                                void handleContainerSelect(containerOptions[containerHighlightIndex]);
                                            }
                                        }}
                                        placeholder="Type to search..."
                                        maxLength={11}
                                        className="pr-10"
                                    />
                                    <Search className="absolute right-3 top-1/2 -translate-y-1/2 h-4 w-4 text-gray-400" />
                                </div>
                                
                                {/* Dropdown - styled exactly like Select dropdown */}
                                {showDropdown && containerOptions.length > 0 && (
                                    <div className="absolute z-50 w-full mt-1 bg-white text-gray-900 border border-gray-200 rounded-md shadow-md max-h-96 overflow-hidden">
                                        <div
                                            className="p-1 max-h-[200px] overflow-auto [&::-webkit-scrollbar]:w-2 [&::-webkit-scrollbar-track]:bg-gray-100 [&::-webkit-scrollbar-thumb]:bg-gray-300 [&::-webkit-scrollbar-thumb]:rounded-full [&::-webkit-scrollbar-thumb]:hover:bg-gray-400"
                                            style={{ scrollbarWidth: 'thin', scrollbarColor: '#d1d5db #f3f4f6' }}
                                        >
                                            {containerOptions.map((container, idx) => (
                                                <div
                                                    key={container.i_id}
                                                    onClick={() => handleContainerSelect(container)}
                                                    className={`relative flex w-full cursor-default items-center gap-2 rounded-sm py-1.5 pr-8 pl-2 text-sm outline-hidden select-none hover:bg-blue-50 hover:text-gray-900 text-gray-900 ${idx === containerHighlightIndex ? 'bg-blue-50' : ''}`}
                                                >
                                                    {container.container_no}
                                                </div>
                                            ))}
                                        </div>
                                    </div>
                                )}
                            </div>

                            {/* Non-Editable Auto-filled Fields */}
                            <div>
                                <Label>Client</Label>
                                <Input value={formData.client_name} disabled className="bg-gray-50" />
                            </div>

                            <div>
                                <Label>Size Type</Label>
                                <Input value={formData.size_type_display} disabled className="bg-gray-50" />
                            </div>

                            <div>
                                <Label>ISO Code</Label>
                                <Input value={formData.iso_code} disabled className="bg-gray-50" />
                            </div>

                            <div>
                                <Label>Plate No.</Label>
                                <Input value={formData.plate_no} disabled className="bg-gray-50" />
                            </div>

                            <div>
                                <Label>Checker</Label>
                                <Input value={checkerName} disabled className="bg-gray-50" />
                            </div>

                            <div className="relative top-2">
                                <div className="flex items-center justify-between gap-2"><Label>Hauler <span className="text-red-500">*</span></Label><span className="text-xs text-gray-500">EX: NJM, GOLINK, AIT, MMLRR</span></div>
                                <Input
                                    data-history-key="gateinout.hauler"
                                    value={formData.hauler}
                                    onChange={(e) => handleInputChange('hauler', e.target.value)}
                                />
                            </div>
                            
                            <div className="relative top-2">
                                <Label>Status <span className="text-red-500">*</span></Label>
                                <Select value={formData.status} onValueChange={(value) => handleInputChange('status', value)} disabled={!isContainerSelected}>
                                    <SelectTrigger>
                                        <SelectValue placeholder="Select status" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {statusOptions.map((status) => (
                                            <SelectItem key={status.s_id} value={status.s_id.toString()}>
                                                {status.status}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                        </div>

                        {/* COLUMN 2: Editable Fields 1 */}
                        <div className="space-y-4">

                            <div>
                                <Label>Vessel <span className="text-red-500">*</span></Label>
                                <Input
                                    data-history-key="gateinout.vessel"
                                    value={formData.vessel}
                                    onChange={(e) => handleInputChange('vessel', e.target.value)}
                                    disabled={!isContainerSelected}
                                />
                            </div>

                            <div>
                                <Label>Voyage <span className="text-red-500">*</span></Label>
                                <Input
                                    data-history-key="gateinout.voyage"
                                    value={formData.voyage}
                                    onChange={(e) => handleInputChange('voyage', e.target.value)}
                                    disabled={!isContainerSelected}
                                />
                            </div>

                            <div>
                                <Label>Hauler Driver <span className="text-red-500">*</span></Label>
                                <Input
                                    data-history-key="gateinout.hauler_driver"
                                    value={formData.hauler_driver}
                                    onChange={(e) => handleInputChange('hauler_driver', e.target.value)}
                                    disabled={!isContainerSelected}
                                />
                            </div>

                            <div>
                                <Label>License Number <span className="text-red-500">*</span></Label>
                                <Input
                                    data-history-key="gateinout.license_no"
                                    value={formData.license_no}
                                    onChange={(e) => handleInputChange('license_no', e.target.value)}
                                    disabled={!isContainerSelected}
                                />
                            </div>

                            <div>
                                <Label>Location <span className="text-red-500">*</span></Label>
                                <Input
                                    data-history-key="gateinout.location"
                                    value={formData.location}
                                    onChange={(e) => handleInputChange('location', e.target.value)}
                                    disabled={!isContainerSelected}
                                />
                            </div>
                            
                            <div>
                                <Label>Load <span className="text-red-500">*</span></Label>
                                <Select value={formData.load} onValueChange={(value) => handleInputChange('load', value)} disabled={!isContainerSelected}>
                                    <SelectTrigger>
                                        <SelectValue placeholder="Select load" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {loadOptions.map((load) => (
                                            <SelectItem key={load.l_id} value={load.l_id.toString()}>
                                                {load.type}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                            <div>
                                <Label>Chasis <span className="text-red-500">*</span></Label>
                                <Input
                                    data-history-key="gateinout.chasis"
                                    value={formData.chasis}
                                    onChange={(e) => handleInputChange('chasis', e.target.value)}
                                    disabled={!isContainerSelected}
                                />
                            </div>
                            
                            <div>
                                <Label>Seal No. <span className="text-red-500">*</span></Label>
                                <Input
                                    data-history-key="gateinout.seal_no"
                                    data-field="seal_no"
                                    data-history-enter-next="true"
                                    value={formData.seal_no}
                                    onChange={(e) => handleInputChange('seal_no', e.target.value)}
                                    disabled={!isContainerSelected}
                                />
                            </div>
                        </div>

                        {/* COLUMN 3: Editable Fields 2 + New Inputs */}
                        <div className="space-y-4">


                            <div>
                                <Label>Contact No. <span className="text-red-500">*</span></Label>
                                <Input
                                    data-history-key="gateinout.contact_no"
                                    data-field="contact_no"
                                    value={formData.contact_no || '+63  '}
                                    maxLength={17}
                                    placeholder="+63  9XX-XXX-XXXX"
                                    onChange={(e) => handleInputChange('contact_no', e.target.value)}
                                    disabled={!isContainerSelected}
                                />
                            </div>

                            <div>
                                <Label>Booking <span className="text-red-500">*</span></Label>
                                <div className="relative">
                                    <Input
                                        value={bookingSearchTerm}
                                        onChange={(e) => {
                                            const bookingValue = e.target.value.toUpperCase();
                                            setBookingSearchTerm(bookingValue);
                                            setBookingHighlightIndex(0);
                                            if (bookingValue.length >= 1) {
                                                fetchBookingsList(bookingValue);
                                            } else {
                                                setShowBookingDropdown(false);
                                                setBookingHighlightIndex(-1);
                                            }
                                        }}
                                        onKeyDown={(e) => {
                                            if (!showBookingDropdown || bookingOptions.length === 0) return;

                                            if (e.key === 'ArrowDown') {
                                                e.preventDefault();
                                                setBookingHighlightIndex((previous) => (previous + 1) % bookingOptions.length);
                                            } else if (e.key === 'ArrowUp') {
                                                e.preventDefault();
                                                setBookingHighlightIndex((previous) => previous <= 0 ? bookingOptions.length - 1 : previous - 1);
                                            } else if (e.key === 'Enter' && bookingHighlightIndex >= 0) {
                                                e.preventDefault();
                                                void handleBookingSelect(bookingOptions[bookingHighlightIndex].book_no);
                                                setShowBookingDropdown(false);
                                                setBookingHighlightIndex(-1);
                                            }
                                        }}
                                        onFocus={() => {
                                            if (bookingOptions.length > 0 && bookingSearchTerm.length > 0) {
                                                setShowBookingDropdown(true);
                                            }
                                        }}
                                        placeholder="Search booking..."
                                        disabled={!isContainerSelected}
                                        autoComplete="off"
                                    />
                                    
                                    {/* Booking Dropdown - Shows matching bookings for same client */}
                                    {showBookingDropdown && bookingOptions.length > 0 && (
                                        <div className="absolute z-50 w-full mt-1 bg-white text-gray-900 border border-gray-200 rounded-md shadow-md max-h-48 overflow-hidden">
                                            <div
                                                className="p-1 max-h-[150px] overflow-auto [&::-webkit-scrollbar]:w-2 [&::-webkit-scrollbar-track]:bg-gray-100 [&::-webkit-scrollbar-thumb]:bg-gray-300 [&::-webkit-scrollbar-thumb]:rounded-full [&::-webkit-scrollbar-thumb]:hover:bg-gray-400"
                                                style={{ scrollbarWidth: 'thin', scrollbarColor: '#d1d5db #f3f4f6' }}
                                            >
                                                {bookingOptions.map((booking, idx) => (
                                                    <div
                                                        key={idx}
                                                        onClick={() => handleBookingSelect(booking.book_no)}
                                                        className={`relative flex w-full cursor-default items-center gap-2 rounded-sm py-1.5 pr-8 pl-2 text-sm outline-hidden select-none hover:bg-blue-50 hover:text-gray-900 text-gray-900 ${idx === bookingHighlightIndex ? 'bg-blue-50' : ''}`}
                                                    >
                                                        {booking.book_no}
                                                    </div>
                                                ))}
                                            </div>
                                        </div>
                                    )}
                                </div>
                            </div>

                            <div>
                                <Label>Shipper <span className="text-red-500">*</span></Label>
                                <Input value={formData.shipper} maxLength={75} disabled className="bg-gray-50" />
                            </div>

                            <div>
                                <Label>Deduct in Booking <span className="text-red-500">*</span></Label>
                                <Select value={formData.save_and_book} onValueChange={(value) => handleInputChange('save_and_book', value)} disabled={!isContainerSelected || !formData.booking}>
                                    <SelectTrigger>
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {!selectedBookingRemainingList.includes(formData.container_no.replace(/\s+/g, '').toUpperCase()) && Number(selectedBookingSlots[String(sizeTypeOptions.find(
                                            (sizeType) => String(sizeType.s_id) === String(formData.size_type)
                                        )?.size)] || 0) > 0 && (
                                            <SelectItem value="YES_COUNT">YES - container count</SelectItem>
                                        )}
                                        {selectedBookingRemainingList.includes(formData.container_no.replace(/\s+/g, '').toUpperCase()) && (
                                            <SelectItem value="YES_LIST">YES - container list</SelectItem>
                                        )}
                                        <SelectItem value="NO">NO</SelectItem>
                                    </SelectContent>
                                </Select>
                            </div>

                            <div>
                                <Label>Approval Remarks</Label>
                                <Textarea
                                    value={formData.approval_remarks}
                                    readOnly
                                    tabIndex={-1}
                                    aria-disabled="true"
                                    className="min-h-[60px] resize-y overflow-auto bg-gray-50 text-gray-500 cursor-default"
                                />
                            </div>

                            <div>
                                <Label>Gate In Remarks</Label>
                                <Textarea
                                    value={formData.gate_in_remarks}
                                    readOnly
                                    tabIndex={-1}
                                    aria-disabled="true"
                                    className="min-h-[60px] resize-y overflow-auto bg-gray-50 text-gray-500 cursor-default"
                                />
                            </div>

                            <div>
                                <Label>Remarks <span className="text-red-500">*</span></Label>
                                <Textarea
                                    data-field="remarks"
                                    value={formData.remarks}
                                    onChange={(e) => handleInputChange('remarks', e.target.value)}
                                    className="min-h-[80px]"
                                    disabled={!isContainerSelected}
                                />
                            </div>

                        </div>
                    </div>

                    <ContainerImagesStrip
                        open={open}
                        containerNo={formData.container_no || record?.container_no}
                        dateAdded={record?.date_added}
                        dateCompleted={record?.date_completed}
                        gateStatus="OUT"
                    />

                    <DialogFooter>
                        <ModernButton type="button" variant="toggle" onClick={onClose}>
                            Cancel
                        </ModernButton>
                        {docsFeePreview?.is_exception && (
                            <ModernButton type="button" variant="primary" onClick={() => setShowDocsFeeModal(true)}>
                                <FileText className="h-4 w-4" />
                                Fee
                            </ModernButton>
                        )}
                        <ModernButton
                            type="button"
                            variant="add"
                            // Do not pass React's MouseEvent as queueConfirmed.
                            // handleConfirm expects a boolean and Axios must serialize it.
                            onClick={() => handleConfirm()}
                            disabled={isSubmitting}
                        >
                            <Printer className="h-4 w-4" />
                            {isSubmitting ? 'Saving...' : 'Save & Print'}
                        </ModernButton>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

                <DocsFeeModal
                    open={showDocsFeeModal}
                    onClose={() => setShowDocsFeeModal(false)}
                    gateStatus="OUT"
                    preview={docsFeePreview}
                    clientCode={record?.client_code}
                    containerNo={formData.container_no || record?.container_no}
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
