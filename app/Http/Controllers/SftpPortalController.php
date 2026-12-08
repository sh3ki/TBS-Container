<?php

namespace App\Http\Controllers;

use App\Models\SftpServerUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

class SftpPortalController extends Controller
{
    public function login()
    {
        if (session('sftp_portal_user_id')) {
            $user = SftpServerUser::find((int) session('sftp_portal_user_id'));
            if ($user) return redirect()->route($this->routeName($request, 'sftp.portal'), ['clientCode' => $user->client_code]);
        }
        return Inertia::render('Sftp/Login');
    }

    public function authenticate(Request $request)
    {
        $data = $request->validate(['username' => ['required', 'string'], 'password' => ['required', 'string']]);
        $user = SftpServerUser::where('username', strtolower(trim($data['username'])))->where('is_active', true)->first();
        $valid = false;
        if ($user?->password_encrypted) {
            try { $valid = hash_equals(Crypt::decryptString($user->password_encrypted), $data['password']); } catch (\Throwable) { $valid = false; }
        }
        if (! $valid) return back()->withErrors(['username' => 'Invalid SFTP username or password.'])->withInput($request->only('username'));
        $request->session()->regenerate();
        $request->session()->put(['sftp_portal_user_id' => $user->sftp_user_id, 'sftp_portal_last_activity' => now()->timestamp]);
        return redirect()->route($this->routeName($request, 'sftp.portal'), ['clientCode' => $user->client_code]);
    }

    public function index(Request $request, string $clientCode)
    {
        $user = $this->user($request);
        abort_unless(strtolower($clientCode) === strtolower($user->client_code), 403);
        $files = collect(Storage::disk('edi_sftp')->files($user->client_code))->map(fn (string $path) => [
            'name' => basename($path),
            'size' => Storage::disk('edi_sftp')->size($path),
            'modified_at' => Storage::disk('edi_sftp')->lastModified($path),
        ])->sortByDesc('modified_at')->values();
        return Inertia::render('Sftp/Index', ['user' => ['username' => $user->username, 'client_code' => $user->client_code], 'files' => $files]);
    }

    public function download(Request $request, string $clientCode, string $filename)
    {
        $user = $this->user($request);
        abort_unless(strtolower($clientCode) === strtolower($user->client_code), 403);
        $safeName = basename($filename);
        abort_if($safeName !== $filename || ! Storage::disk('edi_sftp')->exists($user->client_code.'/'.$safeName), 404);
        return Storage::disk('edi_sftp')->download($user->client_code.'/'.$safeName, $safeName, ['Content-Type' => 'text/plain']);
    }

    public function logout(Request $request)
    {
        $request->session()->forget(['sftp_portal_user_id', 'sftp_portal_last_activity']);
        return redirect()->route($this->routeName($request, 'sftp.login'));
    }

    private function user(Request $request): SftpServerUser
    {
        return SftpServerUser::findOrFail((int) $request->session()->get('sftp_portal_user_id'));
    }

    private function routeName(Request $request, string $legacyName): string
    {
        return str_starts_with(strtolower($request->getHost()), 'sftp.')
            ? 'sftp.subdomain.'.substr($legacyName, strlen('sftp.'))
            : $legacyName;
    }
}
