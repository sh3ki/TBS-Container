<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class SftpPortalAuth
{
    public function handle(Request $request, Closure $next)
    {
        $userId = $request->session()->get('sftp_portal_user_id');
        $lastActivity = (int) $request->session()->get('sftp_portal_last_activity', 0);
        if (! $userId || ($lastActivity && now()->timestamp - $lastActivity >= 600)) {
            $request->session()->forget(['sftp_portal_user_id', 'sftp_portal_last_activity']);
            $route = str_starts_with(strtolower($request->getHost()), 'sftp.') ? 'sftp.subdomain.login' : 'sftp.login';
            return redirect()->route($route)->withErrors(['username' => 'Your browser SFTP session expired.']);
        }
        $request->session()->put('sftp_portal_last_activity', now()->timestamp);
        return $next($request);
    }
}
