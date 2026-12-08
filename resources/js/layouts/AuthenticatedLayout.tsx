import { Link, usePage } from '@inertiajs/react';
import { PropsWithChildren, useState, useEffect, useRef } from 'react';
import axios from 'axios';
import { colors } from '@/lib/colors';
import {
    Home,
    Users,
    Calendar,
    FileText,
    FileClock,
    Package,
    LogIn,
    LogOut as LogOutIcon,
    BarChart3,
    FileBarChart,
    Layers,
    Ban,
    ChevronLeft,
    ChevronRight,
    Mail,
    Menu,
    X,
    Images,
    FileCode2,
    Smartphone,
    Settings,
    List,
    Truck,
    Database,
} from 'lucide-react';
import { ModernConfirmDialog } from '@/components/modern/ModernConfirmDialog';
import { Tooltip, TooltipTrigger, TooltipContent } from '@/components/ui/tooltip';

interface User {
    user_id: number;
    username: string;
    full_name: string;
    email: string;
    priv_id: number;
}

interface Permission {
    p_id: number;
    page: string;
    page_name: string;
    page_icon: string;
    category: string;
    arrange_no: number;
    acs_edit: number;
    acs_delete: number;
}

const iconMap: Record<string, React.ReactNode> = {
    dashboard: <Home className="h-5 w-5" />,
    clients: <Users className="h-5 w-5" />,
    users: <Users className="h-5 w-5" />,
    booking: <Calendar className="h-5 w-5" />,
    billing: <FileText className="h-5 w-5" />,
    inventory: <Package className="h-5 w-5" />,
    gateinout: <LogIn className="h-5 w-5" />,
    queue: <List className="h-5 w-5" />,
    'queue-admin': <List className="h-5 w-5" />,
    'queue-planner': <List className="h-5 w-5" />,
    audit: <BarChart3 className="h-5 w-5" />,
    reports: <FileBarChart className="h-5 w-5" />,
    sizetype: <Layers className="h-5 w-5" />,
    bancon: <Ban className="h-5 w-5" />,
    bancontainers: <Ban className="h-5 w-5" />,
    containerimages: <Images className="h-5 w-5" />,
    truckplateimages: <Truck className="h-5 w-5" />,
    database: <Database className="h-5 w-5" />,
    edi: <FileCode2 className="h-5 w-5" />,
    'edi-logs': <FileClock className="h-5 w-5" />,
    'mobile-settings': <Smartphone className="h-5 w-5" />,
    'app-settings': <Settings className="h-5 w-5" />,
};

export default function Authenticated({ children }: PropsWithChildren) {
    const page = usePage();
    const auth = (page.props as Record<string, unknown>).auth as { user: User; permissions: Permission[] };
    
    // Initialize sidebar state from localStorage (desktop only)
    const [sidebarCollapsed, setSidebarCollapsed] = useState(() => {
        const saved = localStorage.getItem('sidebarCollapsed');
        return saved === 'true';
    });
    
    // Mobile menu state
    const [mobileMenuOpen, setMobileMenuOpen] = useState(false);
    const sidebarNavRef = useRef<HTMLElement | null>(null);
    const sidebarScrollTopRef = useRef(0);
    
    const [showLogoutConfirm, setShowLogoutConfirm] = useState(false);
    const currentPath = page.url;

    // Persist sidebar state to localStorage
    useEffect(() => {
        localStorage.setItem('sidebarCollapsed', String(sidebarCollapsed));
    }, [sidebarCollapsed]);

    // Close mobile menu when route changes
    useEffect(() => {
        setMobileMenuOpen(false);
    }, [currentPath]);

    // Keep the menu at the same position when navigating between pages. The
    // layout normally persists across Inertia visits, but storage also covers
    // a full layout remount or browser refresh.
    useEffect(() => {
        const nav = sidebarNavRef.current;

        if (!nav) {
            return;
        }

        const savedScrollTop = Number.parseInt(localStorage.getItem('sidebarScrollTop') || '0', 10);
        const restoreScrollPosition = () => {
            const scrollTop = Number.isFinite(savedScrollTop) ? Math.max(0, savedScrollTop) : 0;
            nav.scrollTop = scrollTop;
            sidebarScrollTopRef.current = scrollTop;
        };

        const frame = window.requestAnimationFrame(restoreScrollPosition);
        const handleScroll = () => {
            sidebarScrollTopRef.current = nav.scrollTop;
            localStorage.setItem('sidebarScrollTop', String(nav.scrollTop));
        };

        nav.addEventListener('scroll', handleScroll, { passive: true });

        return () => {
            window.cancelAnimationFrame(frame);
            localStorage.setItem('sidebarScrollTop', String(sidebarScrollTopRef.current));
            nav.removeEventListener('scroll', handleScroll);
        };
    }, [currentPath]);

    // Category membership comes from the pages.category database column.
    const categories = [
        {
            name: 'Container Operations',
        },
        {
            name: 'Finance & Analytics',
        },
        {
            name: 'App Configuration',
        },
        {
            name: 'Administration',
        }
    ];

    // Keep the existing category sections, but use the database page order
    // inside each section. Deduplicate records in case a privilege has more
    // than one access row for the same page.
    const uniquePermissions = Array.from(
        new Map((auth.permissions || []).map((permission) => [permission.p_id, permission])).values()
    );

    // Group permissions by category
    const groupedPermissions = categories.map(category => ({
        ...category,
        permissions: uniquePermissions
            .filter(p => (
                p.category?.trim().toLowerCase() === category.name.toLowerCase()
                && (p.page.toLowerCase() !== 'containerimages' || Number(p.acs_edit) > 0)
            ))
            .sort((a, b) => {
                return Number(a.arrange_no) - Number(b.arrange_no);
            })
    })).filter(cat => cat.permissions.length > 0);

    const handleLogoutClick = () => {
        setShowLogoutConfirm(true);
    };

    const handleLogout = async () => {
        try {
            // Get fresh CSRF token
            const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');
            
            await axios.post('/api/logout', {}, {
                headers: {
                    'X-CSRF-TOKEN': csrfToken || '',
                }
            });
            window.location.href = '/login';
        } catch (error) {
            console.error('Logout failed:', error);
            // Even if logout fails, redirect to login (session might already be expired)
            window.location.href = '/login';
        }
    };

    const isActivePath = (path: string) => {
        return currentPath === path || currentPath.startsWith(`${path}/`);
    };

    const pagePath = (pageName: string) => `/${pageName}`;

    const isDashboardActive = currentPath === '/dashboard';
    const isEmailAutomationActive = isActivePath('/dashboard/email-automation');

    return (
        <div className="min-h-screen" style={{ backgroundColor: colors.secondary }}>
            {/* Modern Professional Header */}
            <nav 
                className="fixed w-full z-30 top-0 shadow-lg"
                style={{ 
                    backgroundColor: colors.brand.primary,
                    borderBottom: `1px solid ${colors.brand.primary}`,
                }}
            >
                <div className="px-6 h-16 flex items-center justify-between">
                    <div className="flex items-center gap-4">
                        {/* Hamburger Menu for Mobile */}
                        <button
                            onClick={() => setMobileMenuOpen(!mobileMenuOpen)}
                            className="lg:hidden text-white hover:bg-white/10 p-2 rounded-lg transition-all duration-200"
                        >
                            {mobileMenuOpen ? (
                                <X className="w-6 h-6" />
                            ) : (
                                <Menu className="w-6 h-6" />
                            )}
                        </button>

                        {/* Desktop Toggle Button */}
                        <button
                            onClick={() => setSidebarCollapsed(!sidebarCollapsed)}
                            className="hidden lg:block text-white hover:bg-white/10 p-2 rounded-lg transition-all duration-200"
                        >
                            {sidebarCollapsed ? (
                                <ChevronRight className="w-5 h-5" />
                            ) : (
                                <ChevronLeft className="w-5 h-5" />
                            )}
                        </button>

                        <Link href="/dashboard" className="flex items-center gap-3 hover:opacity-90 transition-opacity">
                            <img
                                src="/apple-touch-icon.png"
                                alt="TBS logo"
                                className="h-8 w-8 rounded-md bg-white object-contain"
                            />
                            <div className="text-white">
                                <div className="text-lg font-bold tracking-wide">TBS</div>
                                <div className="text-xs opacity-90 -mt-1 hidden sm:block">Container Yard Management System</div>
                            </div>
                        </Link>
                    </div>

                    <div className="flex items-center gap-3">
                        {/* Notifications */}
                        {/* <button className="relative text-white hover:bg-white/10 p-2.5 rounded-lg transition-all duration-200">
                            <Bell className="h-5 w-5" />
                            <span className="absolute top-1.5 right-1.5 w-2 h-2 bg-red-500 rounded-full animate-pulse"></span>
                        </button> */}

                        {/* User Profile */}
                        <div className="flex items-center gap-3 px-4 py-2 bg-blue/10 rounded-lg transition-all duration-200">
                            <div 
                                className="w-9 h-9 rounded-full flex items-center justify-center font-bold text-white text-sm shadow-md"
                                style={{ backgroundColor: colors.brand.secondary }}
                            >
                                {auth.user?.username?.charAt(0).toUpperCase() || 'A'}
                            </div>
                            <div className="hidden lg:block text-white">
                                <div className="text-sm font-semibold">{auth.user?.full_name || auth.user?.username || 'Admin'}</div>
                                <div className="text-xs opacity-80 -mt-0.5">{auth.user?.email || 'admin@fjpwl.com'}</div>
                            </div>
                        </div>
                    </div>
                </div>
            </nav>

            <div className="flex pt-16">
                {/* Mobile Backdrop Overlay */}
                {mobileMenuOpen && (
                    <div
                        className="fixed inset-0 bg-black/50 z-30 lg:hidden"
                        onClick={() => setMobileMenuOpen(false)}
                    />
                )}

                {/* Modern Professional Sidebar */}
                <aside
                    className={`fixed left-0 top-16 h-[calc(100vh-4rem)] z-40 transition-all duration-300 shadow-2xl flex flex-col
                        ${sidebarCollapsed ? 'lg:w-20' : 'lg:w-64'}
                        ${mobileMenuOpen ? 'translate-x-0' : '-translate-x-full lg:translate-x-0'}
                        w-64
                    `}
                    style={{
                        backgroundColor: colors.sidebar.background,
                    }}
                >
                    {/* Scrollable Menu Section */}
                    <nav ref={sidebarNavRef} className="app-sidebar-scrollbar flex-1 overflow-y-auto overflow-x-hidden py-4">
                        <ul className="space-y-1 px-2">
                            {/* Dashboard */}
                            {uniquePermissions.some((permission) => (
                                permission.page.toLowerCase() === 'dashboard'
                                && permission.category?.trim().toLowerCase() === 'dashboard'
                                && Number(permission.arrange_no) === 0
                            )) && <li>
                                <Tooltip>
                                    <TooltipTrigger asChild>
                                        <Link
                                            href="/dashboard"
                        className={`flex items-center gap-3 rounded-xl px-4 py-3.5 transition-all duration-200 group ${
                            sidebarCollapsed ? 'lg:mx-auto lg:h-[52px] lg:w-[52px] lg:justify-center lg:gap-0 lg:px-0 lg:py-0' : ''
                        } ${
                                                isDashboardActive
                                                    ? 'shadow-lg'
                                                    : 'hover:bg-white/10 hover:text-white'
                                            }`}
                                            style={{
                                                ...(isDashboardActive && { backgroundColor: colors.sidebar.active }),
                                                color: isDashboardActive ? colors.sidebar.text : 'rgba(255, 255, 255, 0.8)',
                                            }}
                                        >
                                            <Home className={`h-5 w-5 flex-shrink-0 ${isDashboardActive ? 'scale-110' : 'group-hover:animate-[wiggle_0.6s_ease-in-out]'} transition-transform`} />
                                            <div className={`flex-1 ${sidebarCollapsed ? 'lg:hidden' : ''}`}>
                                                <div className="text-sm font-semibold">Dashboard</div>
                                            </div>
                                            {!sidebarCollapsed && isDashboardActive && (
                                                <div className="w-1 h-6 rounded-full bg-white"></div>
                                            )}
                                        </Link>
                                    </TooltipTrigger>
                                    {sidebarCollapsed && (
                                        <TooltipContent side="right" className="hidden lg:block bg-gray-700 text-white border-gray-700">
                                            Dashboard
                                        </TooltipContent>
                                    )}
                                </Tooltip>
                            </li>}

                            {/* Dynamic Menu Items by Category */}
                            {groupedPermissions.map((category, categoryIndex) => (
                                <div key={category.name}>
                                    {/* Category Separator with Title - Show for all categories */}
                                    <div className="px-2 py-3 my-1">
                                        {sidebarCollapsed && !mobileMenuOpen ? (
                                            <div className="h-px bg-white/20"></div>
                                        ) : (
                                            <div className="flex items-center gap-2">
                                                <div className="flex-1 h-px bg-white/20"></div>
                                                <span className="text-xs font-bold text-white/60 uppercase tracking-widest whitespace-nowrap px-1">
                                                    {category.name}
                                                </span>
                                                <div className="flex-1 h-px bg-white/20"></div>
                                            </div>
                                        )}
                                    </div>
                                    
                                    {/* Category Items */}
                                    {category.permissions.map((permission) => {
                                        const icon = iconMap[permission.page.toLowerCase()] || <Package className="h-5 w-5" />;
                                        const permissionPath = pagePath(permission.page);
                                        const isActive = isActivePath(permissionPath);

                                        return (
                                            <li key={permission.p_id}>
                                                <Tooltip>
                                                    <TooltipTrigger asChild>
                                                        <Link
                                                            href={permissionPath}
                                className={`flex items-center gap-3 rounded-xl px-4 py-3.5 transition-all duration-200 group ${
                                    sidebarCollapsed ? 'lg:mx-auto lg:h-[52px] lg:w-[52px] lg:justify-center lg:gap-0 lg:px-0 lg:py-0' : ''
                                } ${
                                                                isActive
                                                                    ? 'shadow-lg'
                                                                    : 'hover:bg-white/10 hover:text-white'
                                                            }`}
                                                            style={{
                                                                ...(isActive && { backgroundColor: colors.sidebar.active }),
                                                                color: isActive ? colors.sidebar.text : 'rgba(255, 255, 255, 0.8)',
                                                            }}
                                                        >
                                                            <span className={`${isActive ? 'scale-110' : 'group-hover:animate-[wiggle_0.6s_ease-in-out]'} transition-transform`}>
                                                                {icon}
                                                            </span>
                                                            <span className={`text-sm font-medium flex-1 ${sidebarCollapsed ? 'lg:hidden' : ''}`}>
                                                                {permission.page_name}
                                                            </span>
                                                            {!sidebarCollapsed && isActive && (
                                                                <div className="w-1 h-6 rounded-full bg-white"></div>
                                                            )}
                                                        </Link>
                                                    </TooltipTrigger>
                                                    {sidebarCollapsed && (
                                                        <TooltipContent side="right" className="hidden lg:block bg-gray-700 text-white border-gray-700">
                                                            {permission.page_name}
                                                        </TooltipContent>
                                                    )}
                                                </Tooltip>
                                            </li>
                                        );
                                    })}
                                    
                                    {/* Email Automation removed per request */}
                                </div>
                            ))}

                        </ul>
                    </nav>

                    {/* Logout Button at Bottom */}
                    <div className="border-t border-white/10 p-2">
                        <Tooltip>
                            <TooltipTrigger asChild>
                                <button
                                    onClick={handleLogoutClick}
                    className={`flex w-full items-center gap-3 rounded-xl px-4 py-3.5 text-white/80 transition-all duration-200 group hover:bg-red-500/20 hover:text-white ${
                        sidebarCollapsed ? 'lg:mx-auto lg:h-[52px] lg:w-[52px] lg:justify-center lg:gap-0 lg:px-0 lg:py-0' : ''
                    }`}
                                >
                                    <LogOutIcon className="h-5 w-5 flex-shrink-0 group-hover:scale-110 transition-transform" />
                                    <span className={`text-sm font-medium ${sidebarCollapsed ? 'lg:hidden' : ''}`}>
                                        Logout
                                    </span>
                                </button>
                            </TooltipTrigger>
                            {sidebarCollapsed && (
                                <TooltipContent side="right" className="hidden lg:block bg-gray-700 text-white border-gray-700">
                                    Logout
                                </TooltipContent>
                            )}
                        </Tooltip>
                    </div>
                </aside>

                {/* Main Content Area */}
                <main
                    className={`flex-1 transition-all duration-300 overflow-x-hidden
                        ${sidebarCollapsed ? 'lg:ml-20' : 'lg:ml-64'}
                    `}
                >
                    <div className="p-4 sm:p-8" style={{ backgroundColor: colors.secondary, minHeight: 'calc(100vh - 4rem)' }}>
                        {children}
                    </div>
                </main>
            </div>

            {/* Logout Confirmation Modal */}
            <ModernConfirmDialog
                open={showLogoutConfirm}
                onOpenChange={setShowLogoutConfirm}
                onConfirm={handleLogout}
                title="Confirm Logout"
                description="Are you sure you want to logout?"
                confirmText="Logout"
                cancelText="Cancel"
            />
        </div>
    );
}
