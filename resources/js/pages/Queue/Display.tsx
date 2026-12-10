import {
    activeQueueCardColors,
    activeQueueLabel,
    activeQueueRuntime,
    activeQueueRuntimeColor,
    servingAccentColors,
    servingCardColors,
    servingPlateTextColor,
    servingRuntime,
} from '@/lib/queueServing';
import { Head } from '@inertiajs/react';
import axios from 'axios';
import {
    Bell,
    BellRing,
    CheckCircle2,
    ChevronDown,
    ChevronUp,
    CircleX,
    Languages,
    List,
    Megaphone,
    Pause,
    Radio,
    RotateCwFadingClock,
    ScanQrCode,
    Truck,
    Volume2,
    VolumeX,
    X,
} from 'lucide-react';
import { QRCodeSVG } from 'qrcode.react';
import type { CSSProperties, PointerEvent } from 'react';
import { useEffect, useRef, useState } from 'react';

interface QueueEntry {
    id: number;
    plate_no: string;
    direction?: 'IN' | 'OUT';
    waiting_number?: number;
    serving_number?: number;
    serving_at?: string | null;
    status?:
        | 'waiting'
        | 'standby'
        | 'calling'
        | 'arrived'
        | 'floating'
        | 'serving'
        | 'completed'
        | 'forfeited';
    calling_at?: string | null;
    floating_at?: string | null;
    standby_at?: string | null;
    standby_code?: string | null;
    size_type_size?: string | number | null;
    size_type_type?: string | null;
}

interface QueueEntryDetails {
    plate_no: string;
    client: string;
    size_type: string;
    iso_code: string;
    hauler: string;
}

interface QueueData {
    waiting_in: QueueEntry[];
    waiting_out: QueueEntry[];
    serving: QueueEntry[];
    serving_capacity?: number;
}

interface QueueNotification {
    id: number;
    title?: string | null;
    message: string;
    queue_status?: string | null;
    standby_code?: string | null;
    created_at: string;
}

function normalizePlate(value: string | null | undefined): string {
    return String(value ?? '')
        .replace(/[\s-]+/g, '')
        .toUpperCase();
}

function filterWaitingEntries(
    entries: QueueEntry[],
    plateNo: string,
): QueueEntry[] {
    if (!plateNo) return entries;
    const matchingIndexes = entries
        .map((entry, index) =>
            normalizePlate(entry.plate_no) === plateNo ? index : -1,
        )
        .filter((index) => index >= 0);
    if (matchingIndexes.length === 0) return [];
    return entries.slice(0, Math.max(...matchingIndexes) + 1);
}

function queueSizeType(entry: QueueEntry): string {
    const size = String(entry.size_type_size ?? '').trim();
    const type = String(entry.size_type_type ?? '').trim();
    if (!size || size === '0' || !type || type === '0') return '-';
    return `${size}${type}`;
}

function queueStatusLabel(entry: QueueEntry): string {
    switch (entry.status) {
        case 'calling':
            return 'CALLING';
        case 'floating':
            return 'FLOATING';
        case 'arrived':
            return 'ARRIVED';
        case 'standby':
            return 'STANDBY';
        case 'completed':
            return 'COMPLETED';
        case 'forfeited':
            return 'FORFEITED';
        default:
            return 'WAITING';
    }
}

const emptyQueue: QueueData = { waiting_in: [], waiting_out: [], serving: [] };

function useClock() {
    const [now, setNow] = useState(() => new Date());
    useEffect(() => {
        const timer = window.setInterval(() => setNow(new Date()), 1000);
        return () => window.clearInterval(timer);
    }, []);
    return now;
}

function QueuePanel({
    title,
    direction,
    entries,
    kind,
    servingCapacity = 0,
    now,
    greenServing,
    onEntryClick,
    onNotificationClick,
    visiblePlateNo,
    notificationCount = 0,
    hideCount = false,
    disableScroll = false,
    compactServingHeight = false,
    animateWaitingCards = false,
    statusDisplayActive = false,
}: {
    title: string;
    direction?: 'IN' | 'OUT';
    entries: QueueEntry[];
    kind: 'waiting' | 'serving';
    servingCapacity?: number;
    now: Date;
    greenServing: boolean;
    onEntryClick?: (entry: QueueEntry) => void;
    onNotificationClick?: () => void;
    visiblePlateNo?: string;
    notificationCount?: number;
    hideCount?: boolean;
    disableScroll?: boolean;
    compactServingHeight?: boolean;
    animateWaitingCards?: boolean;
    statusDisplayActive?: boolean;
}) {
    const serving = kind === 'serving';
    const servingInEntries = entries.filter(
        (entry) => entry.direction === 'IN',
    );
    const servingOutEntries = entries.filter(
        (entry) => entry.direction === 'OUT',
    );
    const longestPlateLength = serving
        ? Math.max(8, ...entries.map((entry) => entry.plate_no.length))
        : 0;
    const servingCardWidth = `${longestPlateLength * 1.25 + 9}rem`;

    return (
        <section
            className={`queue-panel ${serving ? 'queue-serving-panel' : ''} flex min-w-0 flex-col overflow-hidden rounded-xl border border-[#d8dde3] shadow-sm ${serving && compactServingHeight ? 'queue-panel-serving-compact' : ''}`}
            style={{ backgroundColor: '#FFFFFF', color: '#31393C' }}
        >
            <header
                className="flex items-center justify-between gap-2 px-4 py-3 sm:px-5"
                style={{
                    backgroundColor: serving ? '#31393C' : '#3E9AF4',
                    color: '#FFFFFF',
                }}
            >
                <div className="flex min-w-0 items-center gap-3">
                    {serving ? (
                        <Radio
                            className="h-7 w-7 shrink-0 sm:h-8 sm:w-8"
                            strokeWidth={2.4}
                        />
                    ) : (
                        <List
                            className="h-7 w-7 shrink-0 sm:h-8 sm:w-8"
                            strokeWidth={2.4}
                        />
                    )}
                    <h2
                        className="flex items-center gap-2 leading-none tracking-wide"
                        style={{
                            fontWeight: 900,
                            fontSize: 'clamp(1.25rem, 2vw, 2rem)',
                        }}
                    >
                        {direction ? (
                            <>
                                <span>{title}</span>
                                <Truck
                                    className="h-5 w-8 shrink-0 sm:h-6 sm:w-10"
                                    strokeWidth={2.5}
                                />
                                <span>{direction}</span>
                            </>
                        ) : (
                            title
                        )}
                    </h2>
                </div>
                {!hideCount && (
                    <div
                        className="tabular-nums"
                        style={{
                            color: '#FFFFFF',
                            fontWeight: 900,
                            fontSize: 'clamp(1.8rem, 3vw, 2.75rem)',
                            lineHeight: 1,
                        }}
                    >
                        {serving
                            ? `${String(entries.length).padStart(2, '0')}/${String(servingCapacity).padStart(2, '0')}`
                            : String(entries.length).padStart(2, '0')}
                    </div>
                )}
            </header>
            <div
                className={`min-h-0 flex-1 ${disableScroll ? 'overflow-hidden' : 'overflow-y-auto'} p-3 sm:p-4 ${serving ? 'queue-serving-content grid content-start gap-3 sm:gap-4' : 'space-y-3 sm:space-y-4'}`}
                style={{
                    backgroundColor: '#FFFFFF',
                    ...(serving
                        ? ({
                              '--serving-card-width': servingCardWidth,
                          } as CSSProperties)
                        : {}),
                }}
            >
                {entries.length === 0 ? (
                    <div
                        className={`flex h-full min-h-[180px] flex-col items-center justify-center px-4 text-center ${serving ? 'col-span-2' : ''}`}
                    >
                        {serving ? (
                            <Truck className="mb-4 h-10 w-10 text-emerald-600" />
                        ) : (
                            <List className="mb-4 h-10 w-10 text-[#3E9AF4]" />
                        )}
                        <p className="text-xl font-bold text-[#31393C]">
                            {serving
                                ? 'No trucks being served'
                                : 'Queue is empty'}
                        </p>
                        <p className="mt-2 text-sm text-[#68737b]">
                            {serving
                                ? 'Serving trucks will appear here.'
                                : 'Waiting trucks will appear here.'}
                        </p>
                    </div>
                ) : (
                    entries.map((entry, index) => {
                        const activeStatus =
                            entry.status === 'calling' ||
                            entry.status === 'floating';
                        const isArrived = entry.status === 'arrived';
                        const isStandby = entry.status === 'standby';
                        const activeColor =
                            activeStatus || isStandby
                                ? activeQueueRuntimeColor(entry, now)
                                : undefined;
                        const pulseClass =
                            entry.status === 'calling'
                                ? 'queue-calling-pulse'
                                : entry.status === 'arrived'
                                  ? 'queue-arrived-pulse'
                                  : entry.status === 'floating' ||
                                      entry.status === 'standby'
                                    ? 'queue-floating-pulse'
                                    : '';
                        const isFloating = entry.status === 'floating';
                        const waitingStatusColor = isArrived
                            ? '#7E22CE'
                            : isStandby
                              ? '#A16207'
                              : isFloating
                                ? '#C2410C'
                                : activeStatus
                                  ? '#1D4ED8'
                                  : '#536170';
                        const isAuthenticatedPlate =
                            Boolean(visiblePlateNo) &&
                            normalizePlate(entry.plate_no) === visiblePlateNo;
                        return (
                            <article
                                data-queue-authenticated-plate={
                                    isAuthenticatedPlate ? 'true' : undefined
                                }
                                key={entry.id}
                                onClick={() => {
                                    onEntryClick?.(entry);
                                    if (isAuthenticatedPlate)
                                        onNotificationClick?.();
                                }}
                                onKeyDown={(event) => {
                                    if (
                                        event.key === 'Enter' ||
                                        event.key === ' '
                                    ) {
                                        onEntryClick?.(entry);
                                        if (isAuthenticatedPlate)
                                            onNotificationClick?.();
                                    }
                                }}
                                role={
                                    onEntryClick || isAuthenticatedPlate
                                        ? 'button'
                                        : undefined
                                }
                                tabIndex={
                                    onEntryClick || isAuthenticatedPlate
                                        ? 0
                                        : undefined
                                }
                                style={
                                    serving
                                        ? {
                                              ...servingCardColors(
                                                  entry.serving_at,
                                                  now,
                                                  greenServing,
                                              ),
                                              gridColumn:
                                                  entry.direction === 'OUT'
                                                      ? 2
                                                      : 1,
                                              gridRow:
                                                  (entry.direction === 'OUT'
                                                      ? servingOutEntries
                                                      : servingInEntries
                                                  ).indexOf(entry) + 1,
                                          }
                                        : isArrived
                                          ? {
                                                backgroundColor: '#FAF5FF',
                                                borderColor: '#D8B4FE',
                                                color: '#6B21A8',
                                            }
                                          : isStandby
                                            ? {
                                                  backgroundColor: '#FEFCE8',
                                                  borderColor: '#FACC15',
                                                  color: '#854D0E',
                                              }
                                            : isFloating
                                              ? {
                                                    backgroundColor: '#FFF7ED',
                                                    borderColor: '#FDBA74',
                                                    color: '#9A3412',
                                                }
                                              : activeStatus
                                                ? activeQueueCardColors()
                                                : undefined
                                }
                                className={`flex items-center gap-3 rounded-xl border px-3 py-3 sm:gap-4 sm:px-4 ${pulseClass} ${serving ? 'queue-serving-card' : isArrived ? 'border-purple-300 bg-purple-50' : isStandby ? 'border-yellow-300 bg-yellow-50' : isFloating ? 'border-orange-300 bg-orange-50' : activeStatus ? 'border-blue-200 bg-blue-50' : 'border-[#dfe3e8] bg-[#f8f9fa]'} ${onEntryClick || isAuthenticatedPlate ? 'cursor-pointer transition hover:brightness-95' : ''}`}
                            >
                                <div
                                    className={`flex h-10 w-10 shrink-0 items-center justify-center rounded-lg text-lg sm:h-12 sm:w-12 sm:text-xl ${serving ? '' : isArrived ? 'bg-purple-500 text-white' : isStandby ? 'bg-yellow-400 text-yellow-950' : isFloating ? 'bg-orange-500 text-white' : activeStatus ? 'bg-[#3E9AF4] text-white' : 'bg-[#e5e8ec] text-[#536170]'}`}
                                    style={{
                                        fontWeight: 900,
                                        ...(serving
                                            ? servingAccentColors(
                                                  entry.serving_at,
                                                  now,
                                                  greenServing,
                                              )
                                            : {}),
                                    }}
                                >
                                    {serving ? (
                                        <Truck className="h-7 w-7" />
                                    ) : entry.status === 'standby' ? (
                                        <Pause className="h-6 w-6 text-white" />
                                    ) : entry.status === 'calling' ? (
                                        <Megaphone className="h-6 w-6" />
                                    ) : entry.status === 'floating' ? (
                                        <RotateCwFadingClock className="h-6 w-6" />
                                    ) : entry.status === 'arrived' ? (
                                        <ScanQrCode className="h-6 w-6 text-white" />
                                    ) : (
                                        String(
                                            entry.waiting_number ?? index + 1,
                                        ).padStart(2, '0')
                                    )}
                                </div>
                                <div className="queue-card-primary-content min-w-0 flex-1">
                                    <div
                                        className={`queue-card-face queue-card-face-plate ${animateWaitingCards ? 'queue-card-face-plate-animated' : ''} ${statusDisplayActive ? 'queue-card-face-plate-status-active' : ''}`}
                                    >
                                        <p
                                            className={`${serving ? 'whitespace-nowrap' : 'break-all'} text-2xl leading-tight sm:text-3xl`}
                                            style={{
                                                fontWeight: 800,
                                                letterSpacing: '0.04em',
                                                color: serving
                                                    ? servingPlateTextColor()
                                                    : '#202a35',
                                            }}
                                        >
                                            {entry.plate_no}
                                        </p>
                                        <p
                                            className={`mt-1 flex items-center gap-2 text-xs sm:text-sm ${serving ? '' : isArrived ? 'text-purple-700' : isStandby ? 'text-yellow-700' : activeStatus ? 'text-blue-700' : 'text-[#68737b]'}`}
                                            style={{
                                                fontWeight: 700,
                                                ...(serving
                                                    ? {
                                                          color: servingAccentColors(
                                                              entry.serving_at,
                                                              now,
                                                              greenServing,
                                                          ).color,
                                                      }
                                                    : isArrived
                                                      ? { color: '#7E22CE' }
                                                      : isStandby || activeStatus
                                                        ? { color: activeColor }
                                                        : {}),
                                            }}
                                        >
                                            {serving
                                                ? greenServing
                                                    ? 'NOW SERVING'
                                                    : servingRuntime(
                                                          entry.serving_at,
                                                          now,
                                                      )
                                                : isArrived
                                                  ? 'Arrived'
                                                  : isStandby || activeStatus
                                                    ? `${activeQueueLabel(entry)} - ${activeQueueRuntime(entry, now)}`
                                                    : 'Waiting'}
                                            {isStandby && entry.standby_code && (
                                                <span className="rounded-md bg-yellow-100 px-2 py-0.5 text-[11px] font-black tracking-wide text-yellow-800">
                                                    {entry.standby_code}
                                                </span>
                                            )}
                                        </p>
                                    </div>
                                    {animateWaitingCards && (
                                        <div
                                            className={`queue-card-face queue-card-face-status ${statusDisplayActive ? 'queue-card-face-status-active' : ''}`}
                                            style={{ color: waitingStatusColor }}
                                        >
                                            {queueStatusLabel(entry)}
                                        </div>
                                    )}
                                </div>
                                <div className="flex shrink-0 items-center gap-2">
                                    {isAuthenticatedPlate && (
                                        <span
                                            className={`relative rounded-md p-0 ${notificationCount > 0 ? 'queue-notification-shake' : ''}`}
                                            aria-label={`${notificationCount} notifications`}
                                        >
                                            <Bell
                                                className="h-5 w-5 fill-current text-[#3E9AF4]"
                                                strokeWidth={2.5}
                                            />
                                            {notificationCount > 0 && (
                                                <span className="absolute -top-1 -right-1 flex h-3 min-w-3 items-center justify-center rounded-full bg-red-600 px-0.5 text-[7px] leading-none font-black text-white ring-1 ring-[#3E9AF4]">
                                                    {notificationCount > 99
                                                        ? '99+'
                                                        : notificationCount}
                                                </span>
                                            )}
                                        </span>
                                    )}
                                    <div className="flex flex-col items-center gap-1">
                                        <span
                                            className={`rounded-md px-3 py-1.5 text-sm font-black tracking-wide ${serving ? '' : isArrived ? 'bg-purple-100 text-purple-700' : isStandby ? 'bg-yellow-100 text-yellow-800' : isFloating ? 'bg-orange-100 text-orange-700' : activeStatus ? 'bg-blue-100 text-blue-700' : 'bg-[#e5e8ec] text-[#536170]'}`}
                                            style={
                                                serving
                                                    ? servingAccentColors(
                                                          entry.serving_at,
                                                          now,
                                                          greenServing,
                                                      )
                                                    : undefined
                                            }
                                        >
                                            {entry.direction ?? direction}
                                        </span>
                                        <span
                                            className="text-xs font-black tracking-wide"
                                            style={{
                                                color: serving
                                                    ? servingAccentColors(
                                                          entry.serving_at,
                                                          now,
                                                          greenServing,
                                                      ).color
                                                    : isArrived
                                                      ? '#7E22CE'
                                                      : isStandby
                                                        ? '#A16207'
                                                        : isFloating
                                                          ? '#C2410C'
                                                          : activeStatus
                                                            ? '#1D4ED8'
                                                            : '#536170',
                                            }}
                                        >
                                            {queueSizeType(entry)}
                                        </span>
                                    </div>
                                </div>
                            </article>
                        );
                    })
                )}
            </div>
        </section>
    );
}

export default function QueueDisplay({
    greenServing = true,
    visiblePlateNo,
    showAll = false,
    showNotifications = true,
    showRulesModal = false,
    allowRulesDismiss = false,
    interactive = false,
    disableWaitingPanelScroll = false,
    compactServingHeight = false,
    animateWaitingCards = false,
    onSessionExpired,
}: {
    greenServing?: boolean;
    visiblePlateNo?: string;
    showAll?: boolean;
    showNotifications?: boolean;
    showRulesModal?: boolean;
    allowRulesDismiss?: boolean;
    interactive?: boolean;
    disableWaitingPanelScroll?: boolean;
    compactServingHeight?: boolean;
    animateWaitingCards?: boolean;
    onSessionExpired?: () => void;
} = {}) {
    const now = useClock();
    const [queue, setQueue] = useState<QueueData>(emptyQueue);
    const [servingCapacity, setServingCapacity] = useState(0);
    const [rulesOpen, setRulesOpen] = useState(showRulesModal);
    const [statusDisplayActive, setStatusDisplayActive] = useState(false);
    const [tutorialStep, setTutorialStep] = useState<number | null>(null);
    const [tutorialTarget, setTutorialTarget] = useState<DOMRect | null>(null);
    const [isFirstWalkthrough, setIsFirstWalkthrough] = useState(true);
    const [advisoryLanguage, setAdvisoryLanguage] = useState<'en' | 'tl'>(
        () => {
            if (typeof window === 'undefined') return 'en';
            return window.localStorage.getItem(
                'tbs_queue_walkthrough_language',
            ) === 'tl'
                ? 'tl'
                : 'en';
        },
    );
    const rulesContentRef = useRef<HTMLDivElement | null>(null);
    const [rulesCanAcknowledge, setRulesCanAcknowledge] = useState(false);

    useEffect(() => {
        if (!animateWaitingCards) {
            setStatusDisplayActive(false);
            return;
        }

        let timer: number | undefined;
        let showingStatus = false;

        const scheduleNext = () => {
            timer = window.setTimeout(() => {
                showingStatus = !showingStatus;
                setStatusDisplayActive(showingStatus);
                scheduleNext();
            }, showingStatus ? 3500 : 7500);
        };

        scheduleNext();
        return () => {
            if (timer !== undefined) window.clearTimeout(timer);
        };
    }, [animateWaitingCards]);

    useEffect(() => {
        if (!rulesOpen) {
            setRulesCanAcknowledge(false);
            return;
        }

        const frame = window.requestAnimationFrame(() => {
            const content = rulesContentRef.current;
            if (content) {
                content.scrollTop = 0;
                setRulesCanAcknowledge(
                    content.scrollTop + content.clientHeight >=
                        content.scrollHeight - 8,
                );
            }
        });

        return () => window.cancelAnimationFrame(frame);
    }, [rulesOpen, advisoryLanguage]);
    const [selectedEntry, setSelectedEntry] = useState<QueueEntry | null>(null);
    const [entryDetails, setEntryDetails] = useState<QueueEntryDetails | null>(
        null,
    );
    const [entryDetailsLoading, setEntryDetailsLoading] = useState(false);
    const [notifications, setNotifications] = useState<QueueNotification[]>([]);
    const [notificationsOpen, setNotificationsOpen] = useState(false);
    const [languageModalOpen, setLanguageModalOpen] = useState(false);
    const [notificationCount, setNotificationCount] = useState(0);
    const [arrivalQr, setArrivalQr] = useState<{
        token: string;
        tokenId: number;
        activeCount: number;
    } | null>(null);
    const [arrivalQrOpen, setArrivalQrOpen] = useState(false);
    const [arrivalQrPosition, setArrivalQrPosition] = useState({
        right: 20,
        bottom: 20,
    });
    const [qrWalkthroughPending, setQrWalkthroughPending] = useState(false);
    const [expandedNotificationIds, setExpandedNotificationIds] = useState<
        number[]
    >([]);
    const adVideoRef = useRef<HTMLVideoElement | null>(null);
    const [adMuted, setAdMuted] = useState(true);
    const adScreenTouchedRef = useRef(false);
    const adLoopedOnceRef = useRef(false);
    const notificationsInitializedRef = useRef(false);
    const knownNotificationIdsRef = useRef<Set<number>>(new Set());
    const notificationsOpenRef = useRef(false);
    const arrivalQrTokenIdRef = useRef<number | null>(null);
    const arrivalQrLoadedRef = useRef(false);
    const arrivalQrDragRef = useRef<{
        x: number;
        y: number;
        right: number;
        bottom: number;
    } | null>(null);
    const time = new Intl.DateTimeFormat('en-PH', {
        hour: '2-digit',
        minute: '2-digit',
        hour12: true,
    }).format(now);
    const date = new Intl.DateTimeFormat('en-PH', {
        weekday: 'long',
        month: 'long',
        day: '2-digit',
        year: 'numeric',
    }).format(now);
    const mobileDateParts = new Intl.DateTimeFormat('en-PH', {
        weekday: 'short',
        month: '2-digit',
        day: '2-digit',
        year: '2-digit',
    }).formatToParts(now);

    const toggleAdAudio = () => {
        const video = adVideoRef.current;
        if (!video) return;

        const nextMuted = !video.muted;
        video.muted = nextMuted;
        setAdMuted(nextMuted);
        void video.play().catch(() => undefined);
    };

    const handleAdEnded = () => {
        const video = adVideoRef.current;
        if (!video) return;

        adLoopedOnceRef.current = true;
        if (adScreenTouchedRef.current) {
            video.muted = false;
            setAdMuted(false);
        }
        video.currentTime = 0;
        void video.play().catch(() => undefined);
    };

    useEffect(() => {
        const enableAdAudioOnFirstInteraction = (
            event: globalThis.PointerEvent,
        ) => {
            const target = event.target as Element | null;
            if (target?.closest('[data-queue-ad-volume]')) return;

            adScreenTouchedRef.current = true;
            const video = adVideoRef.current;
            if (video && adLoopedOnceRef.current) {
                video.muted = false;
                setAdMuted(false);
                void video.play().catch(() => undefined);
            }
        };

        document.addEventListener(
            'pointerdown',
            enableAdAudioOnFirstInteraction,
            true,
        );
        return () =>
            document.removeEventListener(
                'pointerdown',
                enableAdAudioOnFirstInteraction,
                true,
            );
    }, []);

    useEffect(() => {
        const video = adVideoRef.current;
        if (!video) return;

        const startMutedPlayback = () => {
            video.muted = !(
                adScreenTouchedRef.current && adLoopedOnceRef.current
            );
            setAdMuted(video.muted);
            void video.play().catch(() => undefined);
        };

        video.addEventListener('loadeddata', startMutedPlayback);
        video.addEventListener('canplay', startMutedPlayback);
        video.addEventListener('ended', handleAdEnded);
        startMutedPlayback();

        const retryTimer = window.setTimeout(startMutedPlayback, 500);
        return () => {
            video.removeEventListener('loadeddata', startMutedPlayback);
            video.removeEventListener('canplay', startMutedPlayback);
            video.removeEventListener('ended', handleAdEnded);
            window.clearTimeout(retryTimer);
        };
    }, []);
    const mobileDatePart = (type: string) =>
        mobileDateParts.find((part) => part.type === type)?.value ?? '';
    const mobileDate = `${mobileDatePart('weekday').toUpperCase()}, ${mobileDatePart('month')}-${mobileDatePart('day')}-${mobileDatePart('year')}`;
    const normalizedVisiblePlate = normalizePlate(visiblePlateNo);
    const walkthroughStorageKey = normalizedVisiblePlate
        ? `tbs_queue_walkthrough_completed:${normalizedVisiblePlate}`
        : null;
    const hasArrivalQrVisiblePlate =
        normalizedVisiblePlate !== '' &&
        [...queue.waiting_in, ...queue.waiting_out].some(
            (entry) =>
                (entry.status === 'calling' || entry.status === 'floating') &&
                normalizePlate(entry.plate_no) === normalizedVisiblePlate,
        );
    useEffect(() => {
        if (!walkthroughStorageKey || typeof window === 'undefined') return;
        setIsFirstWalkthrough(
            window.sessionStorage.getItem(walkthroughStorageKey) !== '1',
        );
    }, [walkthroughStorageKey]);
    const tutorialTooltipLeft = tutorialTarget
        ? Math.max(
              16,
              Math.min(
                  window.innerWidth - 336,
                  tutorialTarget.left + tutorialTarget.width / 2 - 160,
              ),
          )
        : 16;
    const tutorialTooltipArrowLeft = tutorialTarget
        ? Math.max(
              20,
              Math.min(
                  300,
                  tutorialTarget.left +
                      tutorialTarget.width / 2 -
                      tutorialTooltipLeft -
                      8,
              ),
          )
        : 160;

    useEffect(() => {
        if (!tutorialStep) {
            setTutorialTarget(null);
            return;
        }
        const updateTarget = () => {
            const selector =
                tutorialStep === 1
                    ? '[data-queue-notification-bell="true"]'
                    : tutorialStep === 2
                      ? '[data-queue-authenticated-plate="true"]'
                      : '[data-queue-arrival-qr="true"]';
            const element = document.querySelector<HTMLElement>(selector);
            if (!element) return;
            element.scrollIntoView({ block: 'center', behavior: 'smooth' });
            window.requestAnimationFrame(() =>
                setTutorialTarget(element.getBoundingClientRect()),
            );
        };
        updateTarget();
        window.addEventListener('resize', updateTarget);
        return () => window.removeEventListener('resize', updateTarget);
    }, [tutorialStep, visiblePlateNo, queue, arrivalQr]);
    const displayNotificationCount = notificationCount;

    const loadNotifications = async (resetExpansion = false) => {
        if (!showNotifications) return;
        try {
            const response = await axios.get('/api/queue/notifications');
            if (response.data.success) {
                const nextNotifications = Array.isArray(response.data.data)
                    ? response.data.data
                    : [];
                const hasNewNotification =
                    notificationsInitializedRef.current &&
                    nextNotifications.some(
                        (notification: QueueNotification) =>
                            !knownNotificationIdsRef.current.has(
                                notification.id,
                            ),
                    );
                const shouldOpenForNewNotification =
                    hasNewNotification && !notificationsOpenRef.current;
                knownNotificationIdsRef.current = new Set(
                    nextNotifications.map(
                        (notification: QueueNotification) => notification.id,
                    ),
                );
                notificationsInitializedRef.current = true;
                setNotifications(nextNotifications);
                setExpandedNotificationIds((current) => {
                    if (resetExpansion || shouldOpenForNewNotification)
                        return nextNotifications[0]?.id
                            ? [nextNotifications[0].id]
                            : [];
                    const validIds = current.filter((id) =>
                        nextNotifications.some(
                            (notification: QueueNotification) =>
                                notification.id === id,
                        ),
                    );
                    if (hasNewNotification)
                        return nextNotifications[0]?.id
                            ? [
                                  nextNotifications[0].id,
                                  ...validIds.filter(
                                      (id) => id !== nextNotifications[0].id,
                                  ),
                              ]
                            : validIds;
                    return validIds.length > 0
                        ? validIds
                        : nextNotifications[0]?.id
                          ? [nextNotifications[0].id]
                          : [];
                });
                setNotificationCount(Number(response.data.count ?? 0));
                if (shouldOpenForNewNotification) {
                    notificationsOpenRef.current = true;
                    setNotificationsOpen(true);
                }
            }
        } catch (error: any) {
            if (error?.response?.status === 401) onSessionExpired?.();
        }
    };

    const loadArrivalQr = async () => {
        if (!showNotifications || !normalizedVisiblePlate) return;
        try {
            const response = await axios.get('/api/queue/arrival-qr');
            const data = response.data;
            if (!data?.active) {
                setArrivalQr(null);
                setArrivalQrOpen(false);
                arrivalQrTokenIdRef.current = null;
                return;
            }
            const next = {
                token: String(data.token),
                tokenId: Number(data.token_id),
                activeCount: Number(data.active_count ?? 1),
            };
            const isNewToken =
                arrivalQrLoadedRef.current &&
                arrivalQrTokenIdRef.current !== next.tokenId;
            arrivalQrTokenIdRef.current = next.tokenId;
            arrivalQrLoadedRef.current = true;
            setArrivalQr(next);
            const walkthroughCompleted =
                typeof window !== 'undefined' && walkthroughStorageKey
                    ? window.sessionStorage.getItem(walkthroughStorageKey) ===
                      '1'
                    : false;
            if (isNewToken && walkthroughCompleted) setArrivalQrOpen(true);
        } catch (error: any) {
            if (error?.response?.status === 401) onSessionExpired?.();
        }
    };

    const handleArrivalQrPointerDown = (
        event: PointerEvent<HTMLButtonElement>,
    ) => {
        event.currentTarget.setPointerCapture(event.pointerId);
        arrivalQrDragRef.current = {
            x: event.clientX,
            y: event.clientY,
            right: arrivalQrPosition.right,
            bottom: arrivalQrPosition.bottom,
        };
    };

    const handleArrivalQrPointerMove = (
        event: PointerEvent<HTMLButtonElement>,
    ) => {
        const start = arrivalQrDragRef.current;
        if (!start) return;
        setArrivalQrPosition({
            right: Math.max(
                8,
                Math.min(
                    window.innerWidth - 72,
                    start.right - (event.clientX - start.x),
                ),
            ),
            bottom: Math.max(
                8,
                Math.min(
                    window.innerHeight - 72,
                    start.bottom - (event.clientY - start.y),
                ),
            ),
        });
    };

    const handleArrivalQrPointerUp = () => {
        arrivalQrDragRef.current = null;
    };

    const formatNotificationDate = (value: string) => {
        const parts = new Intl.DateTimeFormat('en-US', {
            month: 'short',
            day: '2-digit',
            year: 'numeric',
            hour: '2-digit',
            minute: '2-digit',
            hour12: true,
        }).formatToParts(new Date(value));
        const part = (type: string) =>
            parts.find((item) => item.type === type)?.value ?? '';
        return {
            date: `${part('month').toUpperCase()} ${part('day')}, ${part('year')}`,
            time: `${part('hour')}:${part('minute')} ${part('dayPeriod')}`,
        };
    };

    const openNotifications = (completeWalkthrough = false) => {
        if (!showNotifications) return;
        setTutorialStep(null);
        if (
            completeWalkthrough &&
            walkthroughStorageKey &&
            typeof window !== 'undefined'
        ) {
            window.sessionStorage.setItem(walkthroughStorageKey, '1');
            setIsFirstWalkthrough(false);
        }
        notificationsOpenRef.current = true;
        setNotificationsOpen(true);
        loadNotifications(true);
    };

    const closeNotifications = () => {
        notificationsOpenRef.current = false;
        setNotificationsOpen(false);
        if (qrWalkthroughPending && hasArrivalQrVisiblePlate) {
            setQrWalkthroughPending(false);
            setTutorialStep(3);
        }
    };

    const dismissRulesAndStartTutorial = () => {
        if (!allowRulesDismiss) return;
        adScreenTouchedRef.current = true;
        adLoopedOnceRef.current = true;
        const video = adVideoRef.current;
        if (video) {
            video.muted = false;
            setAdMuted(false);
            void video.play().catch(() => undefined);
        }
        if (typeof window !== 'undefined') {
            window.localStorage.setItem(
                'tbs_queue_walkthrough_language',
                advisoryLanguage,
            );
        }
        setRulesOpen(false);
        if (showNotifications) {
            setIsFirstWalkthrough(
                walkthroughStorageKey && typeof window !== 'undefined'
                    ? window.sessionStorage.getItem(walkthroughStorageKey) !==
                          '1'
                    : true,
            );
            window.setTimeout(() => setTutorialStep(1), 500);
        }
    };

    const notificationStatusIcon = (status?: string | null) => {
        const iconClass = 'h-5 w-5 shrink-0';
        if (status === 'calling') return <Megaphone className={iconClass} />;
        if (status === 'standby')
            return <Pause className={`${iconClass} text-white`} />;
        if (status === 'floating')
            return <RotateCwFadingClock className={iconClass} />;
        if (status === 'forfeited') return <CircleX className={iconClass} />;
        if (status === 'completed')
            return <CheckCircle2 className={iconClass} />;
        if (status === 'arrived') return <ScanQrCode className={iconClass} />;
        if (status === 'serving') return <Truck className={iconClass} />;
        if (status === 'waiting') return <List className={iconClass} />;
        return <BellRing className={iconClass} />;
    };

    const notificationStatusStyle = (status?: string | null) => {
        if (status === 'calling')
            return {
                card: 'border-blue-200 bg-blue-50',
                title: 'text-blue-700',
                icon: 'bg-[#3E9AF4] text-white',
            };
        if (status === 'standby')
            return {
                card: 'border-yellow-300 bg-yellow-50',
                title: 'text-yellow-800',
                icon: 'bg-yellow-400 text-yellow-950',
            };
        if (status === 'floating')
            return {
                card: 'border-orange-300 bg-orange-50',
                title: 'text-orange-700',
                icon: 'bg-orange-500 text-white',
            };
        if (status === 'forfeited')
            return {
                card: 'border-red-300 bg-red-50',
                title: 'text-red-700',
                icon: 'bg-red-500 text-white',
            };
        if (status === 'completed')
            return {
                card: 'border-emerald-200 bg-emerald-50',
                title: 'text-emerald-700',
                icon: 'bg-emerald-100 text-emerald-700',
            };
        if (status === 'arrived')
            return {
                card: 'border-purple-300 bg-purple-50',
                title: 'text-purple-700',
                icon: 'bg-purple-500 text-white',
            };
        if (status === 'serving')
            return {
                card: 'border-emerald-200 bg-emerald-50',
                title: 'text-emerald-700',
                icon: 'bg-emerald-100 text-emerald-700',
            };
        return {
            card: 'border-[#dfe3e8] bg-[#f8f9fa]',
            title: 'text-[#536170]',
            icon: 'bg-[#e5e8ec] text-[#536170]',
        };
    };

    const openEntryDetails = async (entry: QueueEntry) => {
        if (!interactive) return;
        setSelectedEntry(entry);
        setEntryDetails(null);
        setEntryDetailsLoading(true);
        try {
            const response = await axios.get(
                `/api/queue-internal/entry/${entry.id}`,
            );
            setEntryDetails(response.data.data as QueueEntryDetails);
        } catch (error: any) {
            if (error?.response?.status === 401) onSessionExpired?.();
            setEntryDetails(null);
        } finally {
            setEntryDetailsLoading(false);
        }
    };

    useEffect(() => {
        let active = true;
        const refresh = async () => {
            try {
                const response = await axios.get('/api/queue/display');
                if (active && response.data.success) {
                    const live = response.data.data as QueueData;
                    setQueue({
                        waiting_in: Array.isArray(live.waiting_in)
                            ? live.waiting_in
                            : [],
                        waiting_out: Array.isArray(live.waiting_out)
                            ? live.waiting_out
                            : [],
                        serving: Array.isArray(live.serving)
                            ? live.serving
                            : [],
                    });
                    setServingCapacity(Number(live.serving_capacity ?? 0));
                }
            } catch (error: any) {
                if (error?.response?.status === 401) onSessionExpired?.();
                console.error('Failed to refresh queue display', error);
            }
        };
        refresh();
        loadNotifications();
        loadArrivalQr();
        const timer = window.setInterval(refresh, 5000);
        const notificationTimer = window.setInterval(loadNotifications, 5000);
        const arrivalQrTimer = window.setInterval(loadArrivalQr, 3000);
        return () => {
            active = false;
            window.clearInterval(timer);
            window.clearInterval(notificationTimer);
            window.clearInterval(arrivalQrTimer);
        };
    }, [showNotifications, normalizedVisiblePlate]);

    return (
        <>
            <Head title="Container Queue" />
            <main
                className="flex flex-col overflow-hidden"
                style={{
                    height: '100dvh',
                    backgroundColor: '#EDEEEB',
                    color: '#202a35',
                    colorScheme: 'light',
                }}
            >
                <header className="flex w-full shrink-0 items-center justify-between gap-2 bg-[#3E9AF4] px-2 py-2 text-white shadow-sm sm:gap-4 sm:px-6 sm:py-4">
                    <div className="flex min-w-0 items-center gap-2 sm:gap-3">
                        <div className="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl border border-white/60 bg-white p-1 sm:h-14 sm:w-14">
                            <img
                                src="/apple-touch-icon.png"
                                alt="TBS logo"
                                className="h-full w-full object-contain"
                            />
                        </div>
                        <div className="min-w-0">
                            <div
                                className="text-base leading-tight sm:text-3xl"
                                style={{ fontWeight: 900 }}
                            >
                                TBS Container Yard
                            </div>
                            <div
                                className="text-[10px] leading-tight text-white/95 sm:text-base"
                                style={{ fontWeight: 700 }}
                            >
                                Container Yard Management System
                            </div>
                        </div>
                    </div>
                    <div
                        className="hidden shrink-0 items-center px-3 py-2 text-base tracking-wider text-white uppercase md:flex lg:text-2xl"
                        style={{ fontWeight: 900 }}
                    >
                        <BellRing className="mr-2 h-5 w-5 fill-current" />
                        Live Truck Queue
                    </div>
                    <div className="flex shrink-0 items-center gap-2 sm:gap-4">
                        <div className="hidden text-right sm:block">
                            <div
                                className="text-lg leading-tight tabular-nums sm:text-4xl"
                                style={{ fontWeight: 900 }}
                            >
                                {time}
                            </div>
                            <div
                                className="text-[9px] leading-tight text-white/95 sm:hidden"
                                style={{ fontWeight: 900 }}
                            >
                                {mobileDate}
                            </div>
                            <div
                                className="hidden text-white/95 sm:block sm:text-xl"
                                style={{ fontWeight: 900 }}
                            >
                                {date}
                            </div>
                        </div>
                        {showNotifications && (
                            <div className="flex items-center gap-2">
                                <button
                                    type="button"
                                    onClick={() => setLanguageModalOpen(true)}
                                    className="rounded-md p-0 text-white transition hover:text-white/80"
                                    aria-label="Change language"
                                >
                                    <Languages className="h-5 w-5 sm:h-7 sm:w-7" />
                                </button>
                                <button
                                    data-queue-notification-bell="true"
                                    type="button"
                                    onClick={openNotifications}
                                    className={`relative rounded-md p-0 ${displayNotificationCount > 0 ? 'queue-notification-shake' : ''}`}
                                    aria-label={`Open ${displayNotificationCount} queue notifications`}
                                >
                                    <Bell
                                        className="h-5 w-5 fill-current sm:h-7 sm:w-7"
                                        strokeWidth={2.5}
                                    />
                                    {displayNotificationCount > 0 && (
                                        <span
                                            className="absolute -top-1 -right-1 flex h-3 min-w-3 items-center justify-center rounded-full bg-red-600 px-0.5 text-[7px] leading-none font-black text-white ring-1 ring-[#3E9AF4] sm:-top-1.5 sm:-right-1.5"
                                            aria-label={`${displayNotificationCount} notifications`}
                                        >
                                            {displayNotificationCount > 99
                                                ? '99+'
                                                : displayNotificationCount}
                                        </span>
                                    )}
                                </button>
                            </div>
                        )}
                    </div>
                </header>

                <div
                    className="queue-page-content flex min-h-0 w-full flex-1 flex-col gap-4 overflow-y-auto p-3 sm:gap-5 sm:p-6 lg:p-8"
                    style={{ color: '#202a35', boxSizing: 'border-box' }}
                >
                    <div className="queue-grid grid min-h-0 gap-3 md:gap-4">
                        <div className="queue-waiting-area">
                            <div className="queue-waiting-panels grid min-h-0 gap-3 md:gap-4">
                                <QueuePanel
                                    title="WAITING"
                                    direction="IN"
                                    entries={
                                        showAll
                                            ? queue.waiting_in
                                            : filterWaitingEntries(
                                                  queue.waiting_in,
                                                  normalizedVisiblePlate,
                                              )
                                    }
                                    kind="waiting"
                                    now={now}
                                    greenServing={greenServing}
                                    animateWaitingCards={animateWaitingCards}
                                    statusDisplayActive={statusDisplayActive}
                                    disableScroll={disableWaitingPanelScroll}
                                    onEntryClick={
                                        interactive
                                            ? openEntryDetails
                                            : undefined
                                    }
                                    onNotificationClick={
                                        showNotifications
                                            ? openNotifications
                                            : undefined
                                    }
                                    visiblePlateNo={
                                        showNotifications
                                            ? normalizedVisiblePlate
                                            : undefined
                                    }
                                    notificationCount={
                                        showNotifications
                                            ? displayNotificationCount
                                            : 0
                                    }
                                    hideCount={Boolean(normalizedVisiblePlate)}
                                />
                                <QueuePanel
                                    title="WAITING"
                                    direction="OUT"
                                    entries={
                                        showAll
                                            ? queue.waiting_out
                                            : filterWaitingEntries(
                                                  queue.waiting_out,
                                                  normalizedVisiblePlate,
                                              )
                                    }
                                    kind="waiting"
                                    now={now}
                                    greenServing={greenServing}
                                    animateWaitingCards={animateWaitingCards}
                                    statusDisplayActive={statusDisplayActive}
                                    disableScroll={disableWaitingPanelScroll}
                                    onEntryClick={
                                        interactive
                                            ? openEntryDetails
                                            : undefined
                                    }
                                    onNotificationClick={
                                        showNotifications
                                            ? openNotifications
                                            : undefined
                                    }
                                    visiblePlateNo={
                                        showNotifications
                                            ? normalizedVisiblePlate
                                            : undefined
                                    }
                                    notificationCount={
                                        showNotifications
                                            ? displayNotificationCount
                                            : 0
                                    }
                                    hideCount={Boolean(normalizedVisiblePlate)}
                                />
                            </div>
                            <aside
                                className="queue-driver-notice flex shrink-0 rounded-xl border border-[#d8dde3] px-4 py-3 shadow-sm sm:px-5"
                                style={{
                                    backgroundColor: '#FFFFFF',
                                    color: '#31393C',
                                }}
                            >
                                <div className="min-w-0">
                                    <p
                                        className="text-sm font-semibold sm:text-lg"
                                        style={{ color: '#31393C' }}
                                    >
                                        Queue Status Guide
                                    </p>
                                    <div className="mt-2 grid grid-cols-3 gap-2 text-xs leading-tight sm:text-sm">
                                        <div className="flex items-center gap-2 rounded-lg bg-[#f8f9fa] px-3 py-2">
                                            <List className="h-5 w-5 shrink-0 text-[#536170]" strokeWidth={2.8} />
                                            <div className="flex min-w-0 items-baseline gap-1 whitespace-nowrap"><p className="font-black text-[#536170]">WAITING</p><span className="truncate text-[11px] text-[#68737b]">In line; wait to be called</span></div>
                                        </div>
                                        <div className="flex items-center gap-2 rounded-lg bg-[#FEFCE8] px-3 py-2">
                                            <Pause className="h-5 w-5 shrink-0 text-[#A16207]" strokeWidth={2.8} />
                                            <div className="flex min-w-0 items-baseline gap-1 whitespace-nowrap"><p className="font-black text-[#A16207]">STAND BY</p><span className="truncate text-[11px] text-[#68737b]">Wait for instructions</span></div>
                                        </div>
                                        <div className="flex items-center gap-2 rounded-lg bg-[#EFF6FF] px-3 py-2">
                                            <Megaphone className="h-5 w-5 shrink-0 text-[#1D4ED8]" strokeWidth={2.8} />
                                            <div className="flex min-w-0 items-baseline gap-1 whitespace-nowrap"><p className="font-black text-[#1D4ED8]">CALLING</p><span className="truncate text-[11px] text-[#68737b]">Go to the yard; present QR</span></div>
                                        </div>
                                        <div className="flex items-center gap-2 rounded-lg bg-[#FFF7ED] px-3 py-2">
                                            <RotateCwFadingClock className="h-5 w-5 shrink-0 text-[#C2410C]" strokeWidth={2.8} />
                                            <div className="flex min-w-0 items-baseline gap-1 whitespace-nowrap"><p className="font-black text-[#C2410C]">FLOATING</p><span className="truncate text-[11px] text-[#68737b]">Go to the yard; present QR</span></div>
                                        </div>
                                        <div className="flex items-center gap-2 rounded-lg bg-[#FAF5FF] px-3 py-2">
                                            <ScanQrCode className="h-5 w-5 shrink-0 text-[#7E22CE]" strokeWidth={2.8} />
                                            <div className="flex min-w-0 items-baseline gap-1 whitespace-nowrap"><p className="font-black text-[#7E22CE]">ARRIVED</p><span className="truncate text-[11px] text-[#68737b]">Truck arrived; next to serve</span></div>
                                        </div>
                                        <div className="flex items-center gap-2 rounded-lg bg-[#ECFDF5] px-3 py-2">
                                            <Truck className="h-5 w-5 shrink-0 text-[#047857]" strokeWidth={2.8} />
                                            <div className="flex min-w-0 items-baseline gap-1 whitespace-nowrap"><p className="font-black text-[#047857]">SERVING</p><span className="truncate text-[11px] text-[#68737b]">Truck is being processed</span></div>
                                        </div>
                                    </div>
                                </div>
                            </aside>
                        </div>
                        <div className="queue-serving-area">
                            <QueuePanel
                                title="SERVING"
                                entries={queue.serving}
                                kind="serving"
                                servingCapacity={servingCapacity}
                                now={now}
                                greenServing={greenServing}
                                compactServingHeight={compactServingHeight}
                                onEntryClick={
                                    interactive ? openEntryDetails : undefined
                                }
                                onNotificationClick={
                                    showNotifications
                                        ? openNotifications
                                        : undefined
                                }
                                visiblePlateNo={
                                    showNotifications
                                        ? normalizedVisiblePlate
                                        : undefined
                                }
                                notificationCount={
                                    showNotifications
                                        ? displayNotificationCount
                                        : 0
                                }
                                hideCount={Boolean(normalizedVisiblePlate)}
                            />
                            <div
                                className="queue-video-container relative min-h-0 overflow-hidden rounded-xl border border-[#d8dde3] bg-[#31393C] shadow-sm"
                                aria-label="TBS advertisement video"
                            >
                                <video
                                    ref={adVideoRef}
                                    className="h-full w-full object-cover"
                                    autoPlay
                                    muted={adMuted}
                                    playsInline
                                    preload="auto"
                                >
                                    <source
                                        src="/videos/tbs-ads.mp4"
                                        type="video/mp4"
                                    />
                                </video>
                                <button
                                    type="button"
                                    onClick={toggleAdAudio}
                                    data-queue-ad-volume="true"
                                    className="absolute right-3 bottom-3 flex h-10 w-10 items-center justify-center text-white drop-shadow-[0_1px_3px_rgba(0,0,0,0.9)] transition outline-none hover:text-cyan-200 focus:ring-0 focus:outline-none"
                                    aria-label={
                                        adMuted
                                            ? 'Unmute advertisement'
                                            : 'Mute advertisement'
                                    }
                                    title={
                                        adMuted
                                            ? 'Unmute advertisement'
                                            : 'Mute advertisement'
                                    }
                                >
                                    {adMuted ? (
                                        <VolumeX className="h-5 w-5" />
                                    ) : (
                                        <Volume2 className="h-5 w-5" />
                                    )}
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </main>
            {languageModalOpen && (
                <div
                    className="fixed inset-0 z-50 flex items-center justify-center bg-black/55 px-4 py-6"
                    role="dialog"
                    aria-modal="true"
                    aria-labelledby="queue-display-language-title"
                >
                    <div className="w-full max-w-sm rounded-2xl bg-white p-6 text-center shadow-2xl sm:p-7">
                        {advisoryLanguage === 'en' ? (
                            <>
                                <h2
                                    id="queue-display-language-title"
                                    className="text-xl font-black text-[#202a35]"
                                >
                                    Choose your language
                                </h2>
                                <p className="mt-2 text-sm leading-6 text-[#68737b]">
                                    Select a language for the queue walkthroughs
                                    and guidelines.
                                </p>
                            </>
                        ) : (
                            <>
                                <h2
                                    id="queue-display-language-title"
                                    className="text-xl font-black text-[#202a35]"
                                >
                                    Piliin ang inyong wika
                                </h2>
                                <p className="mt-2 text-sm leading-6 text-[#68737b]">
                                    Pumili ng wika para sa mga walkthrough at
                                    gabay ng pila.
                                </p>
                            </>
                        )}
                        <div className="mt-6 grid grid-cols-2 gap-3">
                            <button
                                type="button"
                                onClick={() => setAdvisoryLanguage('en')}
                                className={`rounded-xl px-4 py-3 text-sm font-bold shadow-sm transition ${advisoryLanguage === 'en' ? 'bg-[#3E9AF4] text-white' : 'border border-[#cbd5e1] bg-white text-[#68737b] hover:border-[#3E9AF4]'}`}
                            >
                                English
                            </button>
                            <button
                                type="button"
                                onClick={() => setAdvisoryLanguage('tl')}
                                className={`rounded-xl px-4 py-3 text-sm font-bold shadow-sm transition ${advisoryLanguage === 'tl' ? 'bg-[#3E9AF4] text-white' : 'border border-[#cbd5e1] bg-white text-[#68737b] hover:border-[#3E9AF4]'}`}
                            >
                                Tagalog
                            </button>
                        </div>
                        <button
                            type="button"
                            onClick={() => {
                                window.localStorage.setItem(
                                    'tbs_queue_walkthrough_language',
                                    advisoryLanguage,
                                );
                                setLanguageModalOpen(false);
                            }}
                            className="mt-4 w-full rounded-xl bg-[#3E9AF4] px-4 py-3 text-sm font-bold text-white shadow-sm transition hover:bg-[#2785dc]"
                        >
                            {advisoryLanguage === 'en'
                                ? 'Continue'
                                : 'Magpatuloy'}
                        </button>
                    </div>
                </div>
            )}
            {showNotifications && normalizedVisiblePlate && arrivalQr && (
                <>
                    <button
                        data-queue-arrival-qr="true"
                        type="button"
                        onPointerDown={handleArrivalQrPointerDown}
                        onPointerMove={handleArrivalQrPointerMove}
                        onPointerUp={handleArrivalQrPointerUp}
                        onClick={() => setArrivalQrOpen(true)}
                        className="queue-arrival-qr-pulse fixed z-30 flex h-14 w-14 touch-none items-center justify-center overflow-hidden rounded-full bg-purple-600 text-white shadow-xl ring-4 ring-purple-200 transition hover:bg-purple-700"
                        style={{
                            right: arrivalQrPosition.right,
                            bottom: arrivalQrPosition.bottom,
                        }}
                        aria-label="Open arrival QR code"
                    >
                        <ScanQrCode className="h-7 w-7" />
                        <span
                            className="queue-arrival-qr-scan-line pointer-events-none absolute right-1/4 left-1/4 h-0.5 rounded-full bg-white shadow-[0_0_5px_rgba(255,255,255,.95)]"
                            aria-hidden="true"
                        />
                    </button>
                    {arrivalQrOpen && (
                        <div
                            className="fixed inset-0 z-30 flex items-center justify-center bg-black/35 px-4 py-6"
                            role="dialog"
                            aria-modal="true"
                            aria-labelledby="arrival-qr-title"
                        >
                            <div className="w-full max-w-sm rounded-2xl bg-white p-5 text-center shadow-2xl">
                                <div className="flex items-center justify-between gap-3">
                                    <h2
                                        id="arrival-qr-title"
                                        className="text-lg font-black text-purple-800"
                                    >
                                        {advisoryLanguage === 'en'
                                            ? 'Present QR Code'
                                            : 'Ipakita ang QR Code'}
                                    </h2>
                                    <button
                                        type="button"
                                        onClick={() => setArrivalQrOpen(false)}
                                        className="rounded-lg p-2 text-slate-500 hover:bg-slate-100"
                                        aria-label={
                                            advisoryLanguage === 'en'
                                                ? 'Close arrival QR code'
                                                : 'Isara ang Arrival QR code'
                                        }
                                    >
                                        <X className="h-5 w-5" />
                                    </button>
                                </div>
                                <p className="mt-2 text-sm text-slate-600">
                                    {advisoryLanguage === 'en'
                                        ? 'Show this QR code to the TBS Guard when your truck arrives at the yard.'
                                        : 'Ipakita ang QR code na ito sa TBS Guard kapag dumating na ang inyong truck sa yard.'}{' '}
                                    {arrivalQr.activeCount > 1
                                        ? advisoryLanguage === 'en'
                                            ? `${arrivalQr.activeCount} Calling/Floating records will be marked arrived.`
                                            : `${arrivalQr.activeCount} Calling/Floating record ang mamarkahang arrived.`
                                        : ''}
                                </p>
                                <div className="mx-auto mt-5 flex w-fit rounded-xl border-4 border-purple-100 bg-white p-3">
                                    <QRCodeSVG
                                        value={arrivalQr.token}
                                        size={240}
                                        level="H"
                                        includeMargin
                                    />
                                </div>
                                <div className="mt-4 inline-flex items-center gap-2 rounded-full bg-purple-50 px-3 py-1.5 text-xs font-bold text-purple-700">
                                    <ScanQrCode className="h-4 w-4" />
                                    {advisoryLanguage === 'en'
                                        ? 'One-time arrival QR'
                                        : 'Isang-gamit na Arrival QR'}
                                </div>
                            </div>
                        </div>
                    )}
                </>
            )}
            {tutorialStep && tutorialTarget && (
                <>
                    <svg
                        className="pointer-events-auto fixed inset-0 z-[60] h-full w-full"
                        aria-hidden="true"
                    >
                        <defs>
                            <mask id="queue-tutorial-mask">
                                <rect width="100%" height="100%" fill="white" />
                                <rect
                                    x={Math.max(
                                        0,
                                        tutorialTarget.left -
                                            (tutorialStep === 1 ||
                                            tutorialStep === 3
                                                ? 18
                                                : 12),
                                    )}
                                    y={Math.max(
                                        0,
                                        tutorialTarget.top -
                                            (tutorialStep === 1 ||
                                            tutorialStep === 3
                                                ? 18
                                                : 12),
                                    )}
                                    width={
                                        tutorialTarget.width +
                                        (tutorialStep === 1 ||
                                        tutorialStep === 3
                                            ? 36
                                            : 24)
                                    }
                                    height={
                                        tutorialTarget.height +
                                        (tutorialStep === 1 ||
                                        tutorialStep === 3
                                            ? 36
                                            : 24)
                                    }
                                    rx={
                                        tutorialStep === 1 || tutorialStep === 3
                                            ? Math.max(
                                                  tutorialTarget.width,
                                                  tutorialTarget.height,
                                              ) /
                                                  2 +
                                              18
                                            : 18
                                    }
                                    fill="black"
                                />
                            </mask>
                        </defs>
                        <rect
                            width="100%"
                            height="100%"
                            fill="rgba(0,0,0,.55)"
                            mask="url(#queue-tutorial-mask)"
                        />
                    </svg>
                    <div
                        className="fixed z-[61]"
                        style={{
                            top:
                                tutorialTarget.top -
                                (tutorialStep === 1 || tutorialStep === 3
                                    ? 18
                                    : 12),
                            left:
                                tutorialTarget.left -
                                (tutorialStep === 1 || tutorialStep === 3
                                    ? 18
                                    : 12),
                            width:
                                tutorialTarget.width +
                                (tutorialStep === 1 || tutorialStep === 3
                                    ? 36
                                    : 24),
                            height:
                                tutorialTarget.height +
                                (tutorialStep === 1 || tutorialStep === 3
                                    ? 36
                                    : 24),
                            borderRadius:
                                tutorialStep === 1 || tutorialStep === 3
                                    ? '9999px'
                                    : '18px',
                        }}
                        onClick={(event) => {
                            event.stopPropagation();
                            if (tutorialStep === 2) {
                                openNotifications();
                                if (hasArrivalQrVisiblePlate)
                                    setQrWalkthroughPending(true);
                                else if (
                                    walkthroughStorageKey &&
                                    typeof window !== 'undefined'
                                )
                                    window.sessionStorage.setItem(
                                        walkthroughStorageKey,
                                        '1',
                                    );
                            }
                            if (tutorialStep === 3) {
                                setArrivalQrOpen(true);
                                setTutorialStep(null);
                                if (
                                    walkthroughStorageKey &&
                                    typeof window !== 'undefined'
                                )
                                    window.sessionStorage.setItem(
                                        walkthroughStorageKey,
                                        '1',
                                    );
                            }
                            if (tutorialStep === 1 && !isFirstWalkthrough) {
                                openNotifications();
                                if (hasArrivalQrVisiblePlate)
                                    setQrWalkthroughPending(true);
                            }
                        }}
                        role={
                            tutorialStep === 2 ||
                            tutorialStep === 3 ||
                            (tutorialStep === 1 && !isFirstWalkthrough)
                                ? 'button'
                                : undefined
                        }
                        tabIndex={
                            tutorialStep === 2 ||
                            tutorialStep === 3 ||
                            (tutorialStep === 1 && !isFirstWalkthrough)
                                ? 0
                                : -1
                        }
                        aria-label={
                            tutorialStep === 3
                                ? 'Open arrival QR code'
                                : tutorialStep === 2
                                  ? 'Open notifications for this plate'
                                  : tutorialStep === 1 && !isFirstWalkthrough
                                    ? 'Open notifications'
                                    : undefined
                        }
                    />
                    <div
                        className="fixed z-[62] w-[calc(100%-2rem)] max-w-xs rounded-2xl bg-white p-4 text-center shadow-2xl"
                        style={{
                            top:
                                tutorialStep === 3
                                    ? Math.max(16, tutorialTarget.top - 150)
                                    : tutorialStep === 1
                                      ? Math.min(
                                            window.innerHeight - 190,
                                            tutorialTarget.bottom + 14,
                                        )
                                      : Math.max(16, tutorialTarget.top - 175),
                            left: tutorialTooltipLeft,
                        }}
                        role="dialog"
                        aria-label="Queue notification tutorial"
                    >
                        <span
                            className={`absolute h-4 w-4 rotate-45 bg-white ${tutorialStep === 1 ? '-top-2 right-7' : '-bottom-2'}`}
                            style={
                                tutorialStep === 1
                                    ? undefined
                                    : { left: tutorialTooltipArrowLeft }
                            }
                        />
                        {tutorialStep === 1 && !isFirstWalkthrough && (
                            <button
                                type="button"
                                onClick={() => {
                                    if (hasArrivalQrVisiblePlate)
                                        setTutorialStep(3);
                                    else setTutorialStep(null);
                                }}
                                className="absolute top-3 right-3 rounded-lg p-1 text-[#68737b] hover:bg-gray-100"
                                aria-label="Close notification guide"
                            >
                                <X className="h-4 w-4" />
                            </button>
                        )}
                        {tutorialStep === 3 && (
                            <button
                                type="button"
                                onClick={() => setTutorialStep(null)}
                                className="absolute top-3 right-3 rounded-lg p-1 text-[#68737b] hover:bg-gray-100"
                                aria-label="Close arrival QR guide"
                            >
                                <X className="h-4 w-4" />
                            </button>
                        )}
                        <p className="text-lg font-black text-[#202a35]">
                            {advisoryLanguage === 'en'
                                ? tutorialStep === 1 && !isFirstWalkthrough
                                    ? 'Your Notifications'
                                    : tutorialStep === 1
                                      ? 'Your notifications'
                                      : tutorialStep === 2
                                        ? 'Your plate number'
                                        : 'Your arrival QR code'
                                : tutorialStep === 1 && !isFirstWalkthrough
                                  ? 'Mga Notification ng Truck'
                                  : tutorialStep === 1
                                    ? 'Mga notification ng truck'
                                    : tutorialStep === 2
                                      ? 'Ang plate number ng inyong truck'
                                      : 'Ang Arrival QR code'}
                        </p>
                        <p className="mt-2 text-sm leading-6 text-[#68737b]">
                            {advisoryLanguage === 'en'
                                ? tutorialStep === 1 && !isFirstWalkthrough
                                    ? "Be sure to check your truck's notifications regularly to stay informed."
                                    : tutorialStep === 1
                                      ? "Click the bell icon to see your truck's notifications and updates. Please check them regularly to stay informed."
                                      : tutorialStep === 2
                                        ? 'Click your plate number box to open its notifications.'
                                        : 'Show this QR code to the TBS Guard when your truck arrives.'
                                : tutorialStep === 1 && !isFirstWalkthrough
                                  ? 'Regular na tingnan ang mga notification ng inyong truck upang manatiling updated.'
                                  : tutorialStep === 1
                                    ? 'I-click ang bell icon upang makita ang mga notification at update ng inyong truck. Regular itong tingnan upang manatiling updated.'
                                    : tutorialStep === 2
                                      ? 'I-click ang plate number ng inyong truck upang makita ang mga notification nito.'
                                      : 'Ipakita ang QR code na ito sa TBS Guard kapag dumating na ang inyong truck.'}
                        </p>
                        {tutorialStep === 1 && isFirstWalkthrough && (
                            <button
                                type="button"
                                onClick={() => setTutorialStep(2)}
                                className="mt-4 rounded-lg bg-[#3E9AF4] px-6 py-2.5 text-sm font-bold text-white shadow-sm hover:bg-[#2785dc]"
                            >
                                {advisoryLanguage === 'en' ? 'Next' : 'Susunod'}
                            </button>
                        )}
                    </div>
                </>
            )}
            {showNotifications && notificationsOpen && (
                <div
                    className="fixed inset-0 z-40 flex items-center justify-center bg-black/45 px-4 py-6"
                    role="dialog"
                    aria-modal="true"
                    aria-labelledby="queue-notifications-title"
                >
                    <div
                        className="flex max-h-[80vh] w-full max-w-lg flex-col overflow-hidden rounded-2xl bg-white shadow-2xl"
                        style={{ color: '#202a35' }}
                    >
                        <div className="flex items-center justify-between gap-4 bg-[#3E9AF4] px-5 py-4 text-white sm:px-6">
                            <div>
                                <h2
                                    id="queue-notifications-title"
                                    className="text-xl font-black"
                                >
                                    Notifications
                                </h2>
                            </div>
                            <div className="flex items-center gap-2">
                                {arrivalQr && (
                                    <button
                                        type="button"
                                        onClick={() => {
                                            notificationsOpenRef.current = false;
                                            setNotificationsOpen(false);
                                            if (
                                                qrWalkthroughPending &&
                                                hasArrivalQrVisiblePlate
                                            ) {
                                                setQrWalkthroughPending(false);
                                                setTutorialStep(3);
                                            } else {
                                                setQrWalkthroughPending(false);
                                                setArrivalQrOpen(true);
                                            }
                                        }}
                                        className="inline-flex items-center gap-1.5 rounded-lg bg-purple-600 px-3 py-2 text-xs font-black text-white shadow-sm hover:bg-purple-700"
                                        aria-label="Open arrival QR code"
                                    >
                                        <ScanQrCode className="h-4 w-4" /> SCAN
                                        QR
                                    </button>
                                )}
                                <button
                                    type="button"
                                    onClick={closeNotifications}
                                    className="rounded-lg p-2 hover:bg-white/15"
                                    aria-label="Close notifications"
                                >
                                    <X className="h-5 w-5" />
                                </button>
                            </div>
                        </div>
                        <div className="overflow-y-auto p-4 sm:p-5">
                            {notifications.length === 0 ? (
                                <p className="py-8 text-center text-sm text-[#68737b]">
                                    No notifications yet.
                                </p>
                            ) : (
                                <div className="space-y-3">
                                    {notifications.map((notification) => {
                                        const expanded =
                                            expandedNotificationIds.includes(
                                                notification.id,
                                            );
                                        const notificationTimestamp =
                                            formatNotificationDate(
                                                notification.created_at,
                                            );
                                        const statusStyle =
                                            notificationStatusStyle(
                                                notification.queue_status,
                                            );
                                        return (
                                            <article
                                                key={notification.id}
                                                className={`rounded-xl border ${statusStyle.card}`}
                                            >
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        setExpandedNotificationIds(
                                                            (current) =>
                                                                expanded
                                                                    ? current.filter(
                                                                          (
                                                                              id,
                                                                          ) =>
                                                                              id !==
                                                                              notification.id,
                                                                      )
                                                                    : [
                                                                          ...current,
                                                                          notification.id,
                                                                      ],
                                                        )
                                                    }
                                                    className="flex w-full items-center justify-between gap-3 p-4 text-left"
                                                    aria-expanded={expanded}
                                                >
                                                    <div
                                                        className={`flex min-w-0 items-center gap-2 text-base font-black ${statusStyle.title}`}
                                                    >
                                                        <span
                                                            className={`flex h-8 w-8 shrink-0 items-center justify-center rounded-lg ${statusStyle.icon}`}
                                                        >
                                                            {notificationStatusIcon(
                                                                notification.queue_status,
                                                            )}
                                                        </span>
                                                        <span
                                                            dangerouslySetInnerHTML={{
                                                                __html:
                                                                    notification.title ||
                                                                    'Queue Notification',
                                                            }}
                                                        />
                                                    </div>
                                                    <div className="flex shrink-0 items-center gap-2">
                                                        <span className="text-right text-[11px] leading-tight font-semibold text-[#68737b] sm:text-xs">
                                                            <span className="block">
                                                                {
                                                                    notificationTimestamp.date
                                                                }
                                                            </span>
                                                            <span className="mt-0.5 block">
                                                                {
                                                                    notificationTimestamp.time
                                                                }
                                                            </span>
                                                        </span>
                                                        {expanded ? (
                                                            <ChevronUp className="h-4 w-4 text-[#68737b]" />
                                                        ) : (
                                                            <ChevronDown className="h-4 w-4 text-[#68737b]" />
                                                        )}
                                                    </div>
                                                </button>
                                                {expanded && (
                                                    <p className="border-t border-current/15 px-4 pt-3 pb-4 text-sm leading-6 whitespace-pre-wrap text-[#31393C]">
                                                        {notification.message}
                                                    </p>
                                                )}
                                            </article>
                                        );
                                    })}
                                </div>
                            )}
                        </div>
                    </div>
                </div>
            )}
            {interactive && selectedEntry && (
                <div
                    className="fixed inset-0 z-40 flex items-center justify-center bg-black/60 px-4 py-6"
                    role="dialog"
                    aria-modal="true"
                    aria-labelledby="queue-entry-details-title"
                >
                    <div
                        className="w-full max-w-md rounded-2xl bg-white p-6 shadow-2xl"
                        style={{ color: '#202a35' }}
                    >
                        <div className="flex items-start justify-between gap-4">
                            <div>
                                <p className="text-xs font-bold tracking-wider text-[#68737b] uppercase">
                                    Queue Entry
                                </p>
                                <h2
                                    id="queue-entry-details-title"
                                    className="mt-1 text-2xl font-black tracking-wide"
                                >
                                    {selectedEntry.plate_no}
                                </h2>
                            </div>
                            <button
                                type="button"
                                onClick={() => {
                                    setSelectedEntry(null);
                                    setEntryDetails(null);
                                }}
                                className="rounded-lg p-1 text-[#68737b] hover:bg-gray-100"
                                aria-label="Close details"
                            >
                                <X className="h-5 w-5" />
                            </button>
                        </div>
                        <div className="mt-6 space-y-4">
                            {entryDetailsLoading ? (
                                <p className="text-sm text-[#68737b]">
                                    Loading pre-inventory details...
                                </p>
                            ) : entryDetails ? (
                                <>
                                    <div>
                                        <p className="text-xs font-bold tracking-wider text-[#68737b] uppercase">
                                            Client
                                        </p>
                                        <p className="mt-1 text-base font-semibold">
                                            {entryDetails.client || '-'}
                                        </p>
                                    </div>
                                    <div>
                                        <p className="text-xs font-bold tracking-wider text-[#68737b] uppercase">
                                            Size/Type
                                        </p>
                                        <p className="mt-1 text-base font-semibold">
                                            {entryDetails.size_type &&
                                            entryDetails.size_type !== '0'
                                                ? entryDetails.size_type
                                                : '-'}
                                        </p>
                                    </div>
                                    <div>
                                        <p className="text-xs font-bold tracking-wider text-[#68737b] uppercase">
                                            ISO Code
                                        </p>
                                        <p className="mt-1 text-base font-semibold">
                                            {entryDetails.iso_code || '-'}
                                        </p>
                                    </div>
                                    <div>
                                        <p className="text-xs font-bold tracking-wider text-[#68737b] uppercase">
                                            Hauler
                                        </p>
                                        <p className="mt-1 text-base font-semibold">
                                            {entryDetails.hauler || '-'}
                                        </p>
                                    </div>
                                </>
                            ) : (
                                <p className="text-sm text-red-600">
                                    Pre-inventory details are unavailable.
                                </p>
                            )}
                        </div>
                    </div>
                </div>
            )}
            {rulesOpen && (
                <div
                    className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 px-4 py-6"
                    role="dialog"
                    aria-modal="true"
                    aria-labelledby="queue-rules-title"
                >
                    <div
                        className="max-h-[calc(100dvh-2rem)] w-full max-w-2xl overflow-hidden rounded-2xl bg-white shadow-2xl"
                        style={{ color: '#202a35' }}
                    >
                        <div className="bg-[#3E9AF4] px-4 py-3 text-white sm:px-8 sm:py-5">
                            <div className="flex min-w-0 items-center gap-2 sm:gap-3">
                                <div className="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-white p-1 shadow-sm sm:h-14 sm:w-14">
                                    <img
                                        src="/apple-touch-icon.png"
                                        alt="TBS logo"
                                        className="h-full w-full object-contain"
                                    />
                                </div>
                                <div className="min-w-0">
                                    <h2
                                        id="queue-rules-title"
                                        className="text-lg font-black tracking-normal whitespace-nowrap sm:text-2xl sm:tracking-wide"
                                    >
                                        {advisoryLanguage === 'en'
                                            ? 'RULES AND GUIDELINES'
                                            : 'MGA PATARAKAN AT GABAY'}
                                    </h2>
                                    <p className="mt-1 text-sm text-white/90">
                                        {advisoryLanguage === 'en'
                                            ? 'Truck Queue Management System'
                                            : 'Sistema ng Pila ng mga Truck'}
                                    </p>
                                </div>
                            </div>
                        </div>
                        <div
                            ref={rulesContentRef}
                            onScroll={(event) => {
                                const content = event.currentTarget;
                                if (
                                    content.scrollTop + content.clientHeight >=
                                    content.scrollHeight - 8
                                ) {
                                    setRulesCanAcknowledge(true);
                                }
                            }}
                            className="max-h-[calc(100dvh-13rem)] overflow-y-auto px-5 py-4 sm:max-h-[65vh] sm:px-8 sm:py-6"
                        >
                            <div className="text-justify">
                                {advisoryLanguage === 'en' ? (
                                    <ol className="list-decimal space-y-4 pl-5 text-justify text-sm leading-6 text-[#263238] sm:text-base">
                                        <li>
                                            Ensure that the truck's plate number
                                            is correct in the booking. This
                                            plate number will be used to
                                            identify the truck in the queue. The
                                            booking must first be verified in
                                            the yard.
                                        </li>
                                        <li>
                                            Once the booking is verified, you
                                            can view your truck's queue status
                                            on this site and receive SMS
                                            notifications regarding the truck's
                                            queue status. Keep the registered
                                            mobile number active to receive SMS
                                            notifications.
                                        </li>
                                        <li>
                                            The truck queue system is designed
                                            to make yard operations and
                                            transactions faster, more organized,
                                            efficient, systematic, and smooth.
                                        </li>
                                        <li>
                                            Trucks must follow their assigned
                                            queue status and must not enter the
                                            yard ahead of their call. Do not
                                            present the Arrival QR code unless
                                            the truck has already arrived at the
                                            yard.
                                        </li>
                                        <li>
                                            Drivers must follow all instructions
                                            from TBS Guard and Operations
                                            personnel.
                                        </li>
                                        <li>
                                            Drivers must comply with all yard
                                            safety rules, speed limits, PPE
                                            requirements, and traffic
                                            instructions.
                                        </li>
                                        <li>
                                            Report incorrect plate numbers,
                                            missing queue records, or delayed
                                            status updates to TBS personnel
                                            immediately.
                                        </li>
                                        <li>
                                            <strong className="text-[#6b7280]">
                                                WAITING (gray)
                                            </strong>{' '}
                                            indicates that the truck is queued
                                            according to its verified booking.
                                            Wait for a notification before
                                            bringing the truck to the yard. The
                                            truck will appear in the WAITING
                                            panels.
                                        </li>
                                        <li>
                                            <strong className="text-[#ca8a04]">
                                                STANDBY (yellow)
                                            </strong>{' '}
                                            indicates that the truck must wait
                                            for the next call. Standby may be
                                            assigned for different reasons. Wait
                                            for a notification before bringing
                                            the truck to the yard.
                                        </li>
                                        <li>
                                            <strong className="text-[#2563eb]">
                                                CALLING (blue)
                                            </strong>{' '}
                                            indicates that the truck is being
                                            called to enter the yard. You will
                                            receive a notification. Present the
                                            Arrival QR code to TBS personnel
                                            upon entry. A 30-minute grace period
                                            applies before the truck becomes
                                            floating.
                                        </li>
                                        <li>
                                            <strong className="text-[#ea580c]">
                                                FLOATING (orange)
                                            </strong>{' '}
                                            indicates that 30 minutes have
                                            passed since the truck was called
                                            and it has not arrived. The truck is
                                            placed on floating status so
                                            succeeding trucks may enter the
                                            yard. Upon arrival, present the
                                            Arrival QR code to TBS personnel. If
                                            the truck does not arrive within 2
                                            hours, the booking will be
                                            forfeited. Please check SimplyBook
                                            for the next available booking
                                            schedule.
                                        </li>
                                        <li>
                                            <strong className="text-[#7c3aed]">
                                                ARRIVED (violet)
                                            </strong>{' '}
                                            - indicates that the truck has
                                            arrived and its Arrival QR code has
                                            been scanned. Follow the
                                            instructions of TBS personnel in the
                                            yard.
                                        </li>
                                        <li>
                                            <strong className="text-[#16a34a]">
                                                SERVING (green)
                                            </strong>{' '}
                                            indicates that the truck is
                                            currently being served inside the
                                            yard. It will appear in the SERVING
                                            panel. Follow the Operations Team's
                                            instructions to ensure a smooth
                                            transaction.
                                        </li>
                                        <li>
                                            <strong className="text-[#16a34a]">
                                                COMPLETED
                                            </strong>{' '}
                                            indicates that the transaction is
                                            complete and the truck has exited
                                            the yard.
                                        </li>
                                        <li>
                                            <strong className="text-[#dc2626]">
                                                FORFEITED
                                            </strong>{' '}
                                            indicates that the truck's booking
                                            was forfeited because it did not
                                            arrive within the 2-hour floating
                                            period. Please check SimplyBook for
                                            the next available booking schedule.
                                        </li>
                                        <li>
                                            SMS notifications may be delayed;
                                            always check this queue page for the
                                            latest status.
                                        </li>
                                        <li>
                                            Yard operating hours are from 8:00
                                            AM to 2:00 AM. Booking verification
                                            is available only from 8:00 AM to
                                            12:00 midnight.
                                        </li>
                                        <li>
                                            Queue and booking information may
                                            only be accessed by the assigned
                                            driver, trucker, or an authorized
                                            representative.
                                        </li>
                                    </ol>
                                ) : (
                                    <ol className="list-decimal space-y-4 pl-5 text-justify text-sm leading-6 text-[#263238] sm:text-base">
                                        <li>
                                            Siguraduhing tama ang plate number
                                            ng truck sa booking. Ito ang plate
                                            number na gagamitin sa pagtukoy sa
                                            truck sa pila. Kailangang ma-verify
                                            muna ang booking sa yard.
                                        </li>
                                        <li>
                                            Kapag verified na ang booking,
                                            makikita ninyo ang status ng pila ng
                                            truck sa site na ito at
                                            makakatanggap kayo ng SMS
                                            notification tungkol sa status ng
                                            pila ng truck. Panatilihing aktibo
                                            ang rehistradong mobile number para
                                            makatanggap ng SMS notifications.
                                        </li>
                                        <li>
                                            Ang sistema ng pila ng mga truck ay
                                            ginawa upang maging mas mabilis,
                                            maayos, episyente, sistematiko, at
                                            tuloy-tuloy ang operasyon at mga
                                            transaksyon sa yard.
                                        </li>
                                        <li>
                                            Dapat sundin ng mga truck ang
                                            nakatalagang status ng pila at hindi
                                            dapat pumasok sa yard bago tawagin.
                                            Huwag ipakita ang Arrival QR code
                                            kung hindi pa dumarating ang truck
                                            sa yard.
                                        </li>
                                        <li>
                                            Dapat sundin ng mga driver ang lahat
                                            ng instructions mula sa TBS Guard at
                                            Operations personnel.
                                        </li>
                                        <li>
                                            Dapat sundin ng mga driver ang lahat
                                            ng safety rules sa yard, speed
                                            limits, PPE requirements, at traffic
                                            instructions.
                                        </li>
                                        <li>
                                            I-report agad sa TBS personnel ang
                                            maling plate number, nawawalang
                                            queue record, o delayed na status
                                            update.
                                        </li>
                                        <li>
                                            <strong className="text-[#6b7280]">
                                                WAITING (gray)
                                            </strong>{' '}
                                            – ibig sabihin ay nakapila na ang
                                            truck ayon sa verified booking.
                                            Maghintay ng notification kung
                                            maaari nang pumunta ang truck sa
                                            yard. Makikita ang inyong truck sa
                                            WAITING panels.
                                        </li>
                                        <li>
                                            <strong className="text-[#ca8a04]">
                                                STANDBY (yellow)
                                            </strong>{' '}
                                            – ibig sabihin ay mag-antabay lamang
                                            sa mga susunod na patawag. Maaaring
                                            may iba't ibang dahilan kung bakit
                                            naka-standby. Hintayin ang
                                            notification kung maaari nang
                                            pumunta ang truck sa yard.
                                        </li>
                                        <li>
                                            <strong className="text-[#2563eb]">
                                                CALLING (blue)
                                            </strong>{' '}
                                            – ibig sabihin ay tinatawag na ang
                                            truck upang pumasok sa yard. May
                                            notification kapag tinatawag na ang
                                            truck. Ipakita ang Arrival QR code
                                            sa TBS personnel sa pagpasok ng
                                            truck. May 30 minutong grace period
                                            bago maging floating ang truck.
                                        </li>
                                        <li>
                                            <strong className="text-[#ea580c]">
                                                FLOATING (orange)
                                            </strong>{' '}
                                            – ibig sabihin ay 30 minuto na mula
                                            nang tawagin ang truck at hindi pa
                                            ito dumarating, kaya naging floating
                                            muna ito upang makapasok ang mga
                                            kasunod na truck sa yard. Kapag
                                            dumating ang truck, ipakita ang
                                            Arrival QR code sa TBS personnel sa
                                            pagpasok. Kapag hindi dumating ang
                                            truck sa loob ng 2 oras, magiging
                                            forfeited na ang booking nito.
                                            Mangyaring tingnan ang SimplyBook
                                            para sa susunod na available na
                                            booking schedule.
                                        </li>
                                        <li>
                                            <strong className="text-[#7c3aed]">
                                                ARRIVED (violet)
                                            </strong>{' '}
                                            – ibig sabihin ay dumating na ang
                                            truck at na-scan na ang Arrival QR
                                            code. Sundin ang instructions ng TBS
                                            personnel sa yard.
                                        </li>
                                        <li>
                                            <strong className="text-[#16a34a]">
                                                SERVING (green)
                                            </strong>{' '}
                                            – ibig sabihin ay kasalukuyang
                                            sineserve sa loob ng yard ang truck.
                                            Makikita ito sa SERVING panel.
                                            Sundin ang instructions ng
                                            Operations Team para sa maayos na
                                            transaksyon.
                                        </li>
                                        <li>
                                            <strong className="text-[#16a34a]">
                                                COMPLETED
                                            </strong>{' '}
                                            - ibig sabihin ay kumpleto na ang
                                            transaction at nakalabas na ang
                                            truck sa yard.
                                        </li>
                                        <li>
                                            <strong className="text-[#dc2626]">
                                                FORFEITED
                                            </strong>{' '}
                                            – ibig sabihin ay forfeited na ang
                                            booking ng truck dahil lumagpas na
                                            ito ng 2 oras na naka-floating at
                                            hindi dumating ang truck sa yard.
                                            Mangyaring tingnan ang SimplyBook
                                            para sa susunod na available na
                                            booking schedule.
                                        </li>
                                        <li>
                                            Maaaring maantala ang SMS
                                            notifications; palaging tingnan ang
                                            page ng pila para sa pinakabagong
                                            status.
                                        </li>
                                        <li>
                                            Ang operating hours ng yard ay mula
                                            8:00 AM hanggang 2:00 AM. Ang
                                            booking verification ay available
                                            lamang mula 8:00 AM hanggang 12:00
                                            midnight.
                                        </li>
                                        <li>
                                            Ang impormasyon tungkol sa pila at
                                            booking ay maaari lamang ma-access
                                            ng assigned driver, trucker, o
                                            awtorisadong representative.
                                        </li>
                                    </ol>
                                )}
                            </div>
                        </div>
                        <div className="flex items-center justify-between gap-4 border-t border-gray-200 px-6 py-4 sm:px-8">
                            <div
                                className="inline-flex rounded-lg bg-[#eef2f6] p-1"
                                role="tablist"
                                aria-label="Guidelines language"
                            >
                                <button
                                    type="button"
                                    role="tab"
                                    aria-selected={advisoryLanguage === 'en'}
                                    onClick={() => {
                                        setAdvisoryLanguage('en');
                                        setRulesCanAcknowledge(false);
                                        rulesContentRef.current?.scrollTo({
                                            top: 0,
                                        });
                                    }}
                                    className={`rounded-md px-3 py-1.5 text-xs font-bold transition ${advisoryLanguage === 'en' ? 'bg-white text-[#3E9AF4] shadow-sm' : 'text-[#68737b]'}`}
                                >
                                    English
                                </button>
                                <button
                                    type="button"
                                    role="tab"
                                    aria-selected={advisoryLanguage === 'tl'}
                                    onClick={() => {
                                        setAdvisoryLanguage('tl');
                                        setRulesCanAcknowledge(false);
                                        rulesContentRef.current?.scrollTo({
                                            top: 0,
                                        });
                                    }}
                                    className={`rounded-md px-3 py-1.5 text-xs font-bold transition ${advisoryLanguage === 'tl' ? 'bg-white text-[#3E9AF4] shadow-sm' : 'text-[#68737b]'}`}
                                >
                                    Tagalog
                                </button>
                            </div>
                            <button
                                type="button"
                                onClick={dismissRulesAndStartTutorial}
                                disabled={
                                    showRulesModal &&
                                    isFirstWalkthrough &&
                                    !rulesCanAcknowledge
                                }
                                className="rounded-lg bg-[#3E9AF4] px-6 py-3 text-sm font-bold text-white shadow-sm transition hover:bg-[#2785dc] disabled:cursor-not-allowed disabled:opacity-50"
                            >
                                {advisoryLanguage === 'en'
                                    ? 'I UNDERSTAND'
                                    : 'NAIINTINDIHAN KO'}
                            </button>
                        </div>
                    </div>
                </div>
            )}
        </>
    );
}
