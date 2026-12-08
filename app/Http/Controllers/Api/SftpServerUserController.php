<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SftpServerUser;
use App\Services\SftpServerUserService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SftpServerUserController extends Controller
{
    public function index(SftpServerUserService $service)
    {
        $this->ensureAdmin();

        return response()->json([
            'success' => true,
            'data' => SftpServerUser::query()->orderBy('client_code')->orderBy('username')->get()->map(function (SftpServerUser $user) use ($service) {
                $password = $service->ensurePassword($user);
                return [
                    'sftp_user_id' => $user->sftp_user_id,
                    'username' => $user->username,
                    'client_code' => $user->client_code,
                    'password' => $password,
                    'is_active' => $user->is_active,
                ];
            })->values(),
            'port' => app(SftpServerUserService::class)->port(),
        ]);
    }

    public function updatePort(Request $request, SftpServerUserService $service)
    {
        $this->ensureAdmin();
        $data = $request->validate(['port' => ['required', 'integer', 'min:1', 'max:65535']]);
        return response()->json(['success' => true, 'port' => $service->updatePort((int) $data['port'])]);
    }

    public function store(Request $request, SftpServerUserService $service)
    {
        $this->ensureAdmin();
        $data = $request->validate([
            'username' => ['required', 'string', 'max:32', 'unique:sftp_server_users,username'],
            'client_code' => ['required', 'string', 'max:80', 'regex:/^[a-z0-9][a-z0-9_-]{0,79}$/i', Rule::exists('clients', 'client_code')->where(fn ($query) => $query->where('archived', 0))],
        ]);

        $result = $service->create($data, (int) $request->user()->user_id);
        return response()->json([
            'success' => true,
            'data' => [
                'sftp_user_id' => $result['user']->sftp_user_id,
                'username' => $result['user']->username,
                'client_code' => $result['user']->client_code,
                'password' => $result['password'],
                'is_active' => $result['user']->is_active,
            ],
            'generated_password' => $result['password'],
            'message' => 'SFTP user created. Save the generated password; it will not be shown again.',
        ], 201);
    }

    public function resetPassword(SftpServerUser $sftpServerUser, SftpServerUserService $service)
    {
        $this->ensureAdmin();
        return response()->json([
            'success' => true,
            'generated_password' => $service->resetPassword($sftpServerUser),
            'message' => 'Password reset. Save the generated password; it will not be shown again.',
        ]);
    }

    public function toggle(SftpServerUser $sftpServerUser, SftpServerUserService $service)
    {
        $this->ensureAdmin();
        $service->setActive($sftpServerUser, ! $sftpServerUser->is_active);
        return response()->json(['success' => true, 'data' => $sftpServerUser->fresh()]);
    }

    public function destroy(SftpServerUser $sftpServerUser, SftpServerUserService $service)
    {
        $this->ensureAdmin();
        $service->delete($sftpServerUser);
        return response()->json(['success' => true]);
    }

    private function ensureAdmin(): void
    {
        abort_unless((int) auth()->id() === 1, 403);
    }
}
