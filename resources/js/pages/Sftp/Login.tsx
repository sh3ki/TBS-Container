import { Head, Form } from '@inertiajs/react';
import { Eye, EyeOff, FileLock2, LockKeyhole, UserRound } from 'lucide-react';
import { useState } from 'react';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import InputError from '@/components/input-error';
import { ModernButton } from '@/components/modern';

export default function Login() {
    const [showPassword, setShowPassword] = useState(false);
    const portalBase = window.location.hostname.toLowerCase().startsWith('sftp.') ? '/edi' : '/sftp/edi';
    return <div className="relative flex min-h-screen items-center justify-center overflow-hidden bg-[#123d69] px-5 py-8">
        <Head title="SFTP Login" />
        <div className="absolute inset-0 bg-[radial-gradient(circle_at_20%_20%,rgba(60,152,238,.55),transparent_35%),linear-gradient(135deg,#123d69,#071d35)]" />
        <main className="relative z-10 w-full max-w-md rounded-[24px] border border-white/70 bg-[#f7fafd]/95 p-8 shadow-2xl backdrop-blur-xl sm:p-10">
            <div className="mb-8 text-center"><div className="mx-auto mb-5 flex h-16 w-16 items-center justify-center rounded-2xl bg-[#3c98ee] text-white shadow-lg"><FileLock2 className="h-8 w-8" /></div><p className="text-xs font-semibold uppercase tracking-[.22em] text-[#206aa7]">EDI file exchange</p><h1 className="mt-2 text-3xl font-semibold tracking-tight text-[#101828]">SFTP Portal</h1><p className="mt-2 text-sm text-[#64748b]">Sign in to access your client files.</p></div>
            <Form action={`${portalBase}/login`} method="post" className="space-y-5">
                {({ processing, errors }) => <><div><Label htmlFor="sftp-username" className="mb-2 block text-sm font-medium">Username</Label><div className="relative"><UserRound className="pointer-events-none absolute left-4 top-1/2 z-10 h-4 w-4 -translate-y-1/2 text-[#6c86a8]" /><Input id="sftp-username" name="username" required autoFocus autoComplete="username" placeholder="Enter SFTP username" className="h-12 pl-11" /></div><InputError message={errors.username} /></div><div><Label htmlFor="sftp-password" className="mb-2 block text-sm font-medium">Password</Label><div className="relative"><LockKeyhole className="pointer-events-none absolute left-4 top-1/2 z-10 h-4 w-4 -translate-y-1/2 text-[#6c86a8]" /><Input id="sftp-password" name="password" required autoComplete="current-password" type={showPassword ? 'text' : 'password'} placeholder="Enter SFTP password" className="h-12 pl-11 pr-11" /><button type="button" onClick={() => setShowPassword((value) => !value)} className="absolute right-3 top-1/2 -translate-y-1/2 p-1 text-[#6c86a8]" aria-label={showPassword ? 'Hide password' : 'Show password'}>{showPassword ? <EyeOff className="h-4 w-4" /> : <Eye className="h-4 w-4" />}</button></div><InputError message={errors.password} /></div><ModernButton type="submit" variant="primary" disabled={processing} className="h-12 w-full">{processing ? <Spinner className="h-5 w-5" /> : <LockKeyhole className="h-4 w-4" />} Sign in</ModernButton><p className="text-center text-xs text-[#7890ad]">Browser sessions expire after 10 minutes of inactivity. SFTP client connections do not expire.</p></>}
            </Form>
        </main>
    </div>;
}
