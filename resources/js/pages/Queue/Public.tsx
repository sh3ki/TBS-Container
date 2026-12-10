import { Head } from '@inertiajs/react';
import axios from 'axios';
import { Lock, Unlock, X } from 'lucide-react';
import { FormEvent, useEffect, useRef, useState } from 'react';
import QueueDisplay from './Display';

const queueWalkthroughLanguageKey = 'tbs_queue_walkthrough_language';

function getSavedWalkthroughLanguage(): 'en' | 'tl' | null {
    if (typeof window === 'undefined') return null;
    const savedLanguage = window.localStorage.getItem(
        queueWalkthroughLanguageKey,
    );
    return savedLanguage === 'en' || savedLanguage === 'tl'
        ? savedLanguage
        : null;
}

export default function QueuePublic() {
    const [checking, setChecking] = useState(true);
    const [authenticated, setAuthenticated] = useState(false);
    const [authenticatedPlate, setAuthenticatedPlate] = useState('');
    const [fullAccess, setFullAccess] = useState(false);
    const [plateNo, setPlateNo] = useState('');
    const [submitting, setSubmitting] = useState(false);
    const [error, setError] = useState('');
    const savedWalkthroughLanguage = getSavedWalkthroughLanguage();
    const [languageChoiceOpen, setLanguageChoiceOpen] = useState(true);
    const [walkthroughOpen, setWalkthroughOpen] = useState(false);
    const [walkthroughLanguage, setWalkthroughLanguage] = useState<'en' | 'tl'>(
        savedWalkthroughLanguage ?? 'en',
    );
    const plateInputRef = useRef<HTMLDivElement | null>(null);
    const [plateInputTarget, setPlateInputTarget] = useState<DOMRect | null>(
        null,
    );

    useEffect(() => {
        axios
            .get('/api/queue/session')
            .then((response) => {
                setAuthenticated(response.data.authenticated === true);
                setAuthenticatedPlate(String(response.data.plate_no ?? ''));
                setFullAccess(response.data.full_access === true);
            })
            .catch(() => setAuthenticated(false))
            .finally(() => setChecking(false));
    }, []);

    useEffect(() => {
        if (!walkthroughOpen) {
            setPlateInputTarget(null);
            return;
        }

        const updatePlateInputTarget = () => {
            setPlateInputTarget(
                plateInputRef.current?.getBoundingClientRect() ?? null,
            );
        };

        updatePlateInputTarget();
        window.addEventListener('resize', updatePlateInputTarget);
        return () =>
            window.removeEventListener('resize', updatePlateInputTarget);
    }, [walkthroughOpen]);

    const login = async (event: FormEvent) => {
        event.preventDefault();
        if (!plateNo.trim() || submitting) return;
        setSubmitting(true);
        setError('');
        try {
            const response = await axios.post('/api/queue/login', {
                plate_no: plateNo
                    .trim()
                    .toUpperCase()
                    .replace(/[\s-]+/g, ''),
            });
            if (response.data.authenticated === true) {
                if (response.data.full_access !== true) {
                    const sessionPlate = String(response.data.plate_no ?? '')
                        .replace(/[\s-]+/g, '')
                        .toUpperCase();
                    sessionStorage.removeItem(
                        `tbs_queue_walkthrough_completed:${sessionPlate}`,
                    );
                }
                setAuthenticated(true);
                setAuthenticatedPlate(
                    String(response.data.plate_no ?? '')
                        .replace(/[\s-]+/g, '')
                        .toUpperCase(),
                );
                setFullAccess(response.data.full_access === true);
                setPlateNo('');
            } else {
                setError('Unable to unlock Queue.');
            }
        } catch (exception: any) {
            setError(
                exception?.response?.data?.message ?? 'Invalid plate number.',
            );
        } finally {
            setSubmitting(false);
        }
    };

    const viewportHeight =
        typeof window !== 'undefined' ? window.innerHeight : 800;
    const walkthroughTop = plateInputTarget ? plateInputTarget.bottom + 24 : 16;
    const walkthroughMaxHeight = Math.max(
        160,
        viewportHeight - walkthroughTop - 16,
    );

    if (checking)
        return (
            <main className="flex min-h-screen items-center justify-center bg-[#0d2238]" />
        );
    if (authenticated)
        return (
            <QueueDisplay
                visiblePlateNo={authenticatedPlate}
                showAll={fullAccess}
                animateWaitingCards
                showNotifications={!fullAccess}
                showRulesModal={!fullAccess}
                allowRulesDismiss={!fullAccess}
                disableWaitingPanelScroll={fullAccess}
                compactServingHeight={fullAccess}
                onSessionExpired={() => window.location.replace('/queue')}
            />
        );

    return (
        <>
            <Head title="Queue" />
            <main
                className="relative flex min-h-screen items-center justify-center overflow-hidden bg-[#123d69] px-4"
                style={{ colorScheme: 'light' }}
            >
                <div
                    aria-hidden="true"
                    className="pointer-events-none fixed inset-0 overflow-hidden bg-[#123d69]"
                >
                    <div
                        className="login-background-drift absolute -inset-[2%] bg-cover bg-center bg-no-repeat"
                        style={{
                            backgroundImage:
                                "url('/images/tbs-maritime-login-bg.png')",
                        }}
                    />
                    <div className="absolute inset-0 bg-[linear-gradient(90deg,rgba(4,30,56,.66)_0%,rgba(8,44,77,.18)_46%,rgba(3,21,42,.38)_100%)]" />
                    <div className="absolute inset-0 bg-[linear-gradient(180deg,rgba(5,31,57,.1)_0%,transparent_45%,rgba(1,15,30,.35)_100%)]" />
                </div>
                <div className="absolute top-9 left-5 z-10 flex items-center gap-4 sm:left-10 lg:left-16 xl:left-20">
                    <div className="flex h-[74px] w-[74px] items-center justify-center rounded-[20px] bg-white shadow-[0_12px_35px_rgba(3,24,44,.18)]">
                        <img
                            src="/apple-touch-icon.png"
                            alt="TBS logo"
                            className="h-[58px] w-[58px] object-contain"
                        />
                    </div>
                    <div>
                        <div className="text-[2.1rem] leading-none font-bold tracking-[-.04em] text-white">
                            TBS
                        </div>
                        <div className="mt-1 text-sm font-medium tracking-[-.01em] text-white/90 sm:text-base">
                            Container Yard Management Suite
                        </div>
                    </div>
                </div>
                <form
                    onSubmit={login}
                    className="relative z-10 w-full max-w-md rounded-2xl border border-white bg-white p-8 shadow-2xl sm:p-10"
                    style={{
                        color: '#111827',
                        backgroundColor: '#FFFFFF',
                        opacity: 1,
                    }}
                >
                    <div className="mb-7 text-center">
                        <div className="mx-auto mb-4 flex h-16 w-16 items-center justify-center rounded-2xl bg-[#3E9AF4] shadow-lg">
                            <Lock className="h-8 w-8 text-white" />
                        </div>
                        <h1
                            className="mt-2 text-2xl font-bold"
                            style={{ color: '#111827' }}
                        >
                            TBS QUEUE
                        </h1>
                        <p
                            className="mt-2 text-sm"
                            style={{ color: '#68737B' }}
                        >
                            {walkthroughLanguage === 'en'
                                ? 'Enter your plate number to view the queue.'
                                : 'Ilagay ang inyong plate number upang makita ang pila.'}
                        </p>
                    </div>
                    <div ref={plateInputRef}>
                        <label
                            htmlFor="queue-plate-login"
                            className="block text-center text-sm font-semibold"
                            style={{ color: '#111827' }}
                        >
                            PLATE NUMBER
                        </label>
                        <input
                            id="queue-plate-login"
                            type="text"
                            value={plateNo}
                            autoFocus
                            readOnly={languageChoiceOpen || walkthroughOpen}
                            autoComplete="off"
                            onChange={(event) =>
                                setPlateNo(event.target.value.toUpperCase())
                            }
                            onCopy={(event) => event.preventDefault()}
                            onCut={(event) => event.preventDefault()}
                            onPaste={(event) => event.preventDefault()}
                            className="mt-2 h-12 w-full rounded-xl border border-[#cbd5e1] bg-white px-4 text-center text-base font-bold tracking-[0.25em] uppercase outline-none focus:border-[#3E9AF4] focus:ring-2 focus:ring-[#3E9AF4]/20"
                            style={{
                                color: '#111827',
                                backgroundColor: '#FFFFFF',
                                colorScheme: 'light',
                            }}
                        />
                    </div>
                    {error && (
                        <p className="mt-4 rounded-lg bg-red-50 px-3 py-2 text-sm font-medium text-red-700">
                            {error}
                        </p>
                    )}
                    <button
                        type="submit"
                        disabled={!plateNo.trim() || submitting}
                        className="mt-6 flex h-12 w-full items-center justify-center gap-2 rounded-xl bg-[#3E9AF4] text-sm font-semibold text-white shadow-lg transition hover:bg-[#2785dc] disabled:cursor-not-allowed disabled:opacity-60"
                    >
                        <Unlock className="h-4 w-4" />
                        {submitting ? 'Unlocking...' : 'Unlock Queue'}
                    </button>
                </form>
            </main>
            {languageChoiceOpen && (
                <div
                    className="fixed inset-0 z-50 flex items-center justify-center bg-black/58 px-4 py-6"
                    role="dialog"
                    aria-modal="true"
                    aria-labelledby="queue-language-choice-title"
                >
                    <div className="w-full max-w-sm rounded-2xl bg-white p-6 text-center shadow-2xl sm:p-7">
                        {walkthroughLanguage === 'en' ? (
                            <>
                                <h2
                                    id="queue-language-choice-title"
                                    className="text-xl font-black text-[#202a35]"
                                >
                                    Choose your language
                                </h2>
                                <p className="mt-2 text-sm leading-6 text-[#68737b]">
                                    Select a language that you want.
                                </p>
                            </>
                        ) : (
                            <>
                                <h2
                                    id="queue-language-choice-title"
                                    className="text-xl font-black text-[#202a35]"
                                >
                                    Piliin ang inyong wika
                                </h2>
                                <p className="mt-2 text-sm leading-6 text-[#68737b]">
                                    Pumili ng wika para sa walkthrough ng pila.
                                </p>
                            </>
                        )}
                        <div className="mt-6 grid grid-cols-2 gap-3">
                            <button
                                type="button"
                                onClick={() => setWalkthroughLanguage('en')}
                                className={`rounded-xl px-4 py-3 text-sm font-bold shadow-sm transition ${walkthroughLanguage === 'en' ? 'bg-[#3E9AF4] text-white' : 'border border-[#cbd5e1] bg-white text-[#68737b] hover:border-[#3E9AF4]'}`}
                            >
                                English
                            </button>
                            <button
                                type="button"
                                onClick={() => setWalkthroughLanguage('tl')}
                                className={`rounded-xl px-4 py-3 text-sm font-bold shadow-sm transition ${walkthroughLanguage === 'tl' ? 'bg-[#3E9AF4] text-white' : 'border border-[#cbd5e1] bg-white text-[#68737b] hover:border-[#3E9AF4]'}`}
                            >
                                Tagalog
                            </button>
                        </div>
                        <button
                            type="button"
                            onClick={() => {
                                window.localStorage.setItem(
                                    queueWalkthroughLanguageKey,
                                    walkthroughLanguage,
                                );
                                setLanguageChoiceOpen(false);
                                setWalkthroughOpen(true);
                            }}
                            className="mt-4 w-full rounded-xl bg-[#3E9AF4] px-4 py-3 text-sm font-bold text-white shadow-sm transition hover:bg-[#2785dc]"
                        >
                            {walkthroughLanguage === 'en'
                                ? 'Continue'
                                : 'Magpatuloy'}
                        </button>
                    </div>
                </div>
            )}
            {walkthroughOpen && (
                <>
                    <svg
                        className="pointer-events-none fixed inset-0 z-40 h-full w-full"
                        aria-hidden="true"
                    >
                        <defs>
                            <mask id="queue-login-walkthrough-mask">
                                <rect width="100%" height="100%" fill="white" />
                                {plateInputTarget && (
                                    <rect
                                        x={plateInputTarget.left - 8}
                                        y={plateInputTarget.top - 8}
                                        width={plateInputTarget.width + 16}
                                        height={plateInputTarget.height + 16}
                                        rx="16"
                                        fill="black"
                                    />
                                )}
                            </mask>
                        </defs>
                        <rect
                            width="100%"
                            height="100%"
                            fill="rgba(0,0,0,.58)"
                            mask="url(#queue-login-walkthrough-mask)"
                        />
                    </svg>
                    <div className="fixed inset-0 z-40" aria-hidden="true" />
                    {plateInputTarget && (
                        <div
                            className="pointer-events-none fixed z-[41] rounded-2xl border-4 border-white shadow-[0_0_0_2px_rgba(62,154,244,.9)]"
                            style={{
                                left: plateInputTarget.left - 8,
                                top: plateInputTarget.top - 8,
                                width: plateInputTarget.width + 16,
                                height: plateInputTarget.height + 16,
                            }}
                            aria-hidden="true"
                        />
                    )}
                    <div
                        className="fixed z-50 w-[calc(100%-2rem)] max-w-lg px-0"
                        style={{
                            top: walkthroughTop,
                            left: '50%',
                            transform: 'translateX(-50%)',
                        }}
                        role="dialog"
                        aria-modal="true"
                        aria-label="Queue walkthrough"
                    >
                        <span
                            className="absolute -top-2 left-1/2 h-5 w-5 -translate-x-1/2 rotate-45 bg-white"
                            aria-hidden="true"
                        />
                        <div
                            className="relative w-full rounded-2xl bg-white p-5 shadow-2xl sm:p-7"
                            style={{
                                color: '#202a35',
                                maxHeight: walkthroughMaxHeight,
                                overflowY: 'auto',
                            }}
                        >
                            <button
                                type="button"
                                onClick={() => setWalkthroughOpen(false)}
                                className="absolute top-3 right-3 rounded-lg p-1 text-[#68737b] hover:bg-gray-100"
                                aria-label="Close queue walkthrough"
                            >
                                <X className="h-5 w-5" />
                            </button>
                            {walkthroughLanguage === 'en' ? (
                                <div className="pr-7">
                                    <h2 className="text-lg font-black text-[#202a35]">
                                        Enter your plate number
                                    </h2>
                                    <p className="mt-1 text-sm text-[#68737b]">
                                        Check your truck's queue status
                                    </p>
                                </div>
                            ) : (
                                <div className="pr-7">
                                    <h2 className="text-lg font-black text-[#202a35]">
                                        Ilagay ang plate number
                                    </h2>
                                    <p className="mt-1 text-sm text-[#68737b]">
                                        Tingnan ang status ng pila ng inyong
                                        truck
                                    </p>
                                </div>
                            )}
                            {walkthroughLanguage === 'en' ? (
                                <div className="mt-4 pr-7 text-sm leading-6 text-[#263238] sm:text-base">
                                    <p>
                                        <strong>
                                            Once your booking is verified,
                                        </strong>{' '}
                                        enter your truck's plate number in the{' '}
                                        <strong>PLATE NUMBER</strong> field.
                                    </p>
                                    <p className="mt-3">
                                        After you unlock the queue, you can view
                                        your truck's current queue status and
                                        updates.
                                    </p>
                                </div>
                            ) : (
                                <div className="mt-4 pr-7 text-sm leading-6 text-[#263238] sm:text-base">
                                    <p>
                                        <strong>
                                            Kapag na-verify na ang inyong
                                            booking,
                                        </strong>{' '}
                                        ilagay ang plate number ng inyong truck
                                        sa <strong>PLATE NUMBER</strong> field.
                                    </p>
                                    <p className="mt-3">
                                        Pagkatapos ma-unlock ang pila, makikita
                                        ninyo ang kasalukuyang status ng pila at
                                        mga update ng inyong truck.
                                    </p>
                                </div>
                            )}
                        </div>
                    </div>
                </>
            )}
        </>
    );
}
