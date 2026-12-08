<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

class SftpServerUser extends Model
{
    protected $table = 'sftp_server_users';
    protected $primaryKey = 'sftp_user_id';

    protected $fillable = [
        'username', 'client_code', 'password_encrypted', 'is_active', 'created_by', 'password_generated_at',
    ];

    protected $hidden = ['password_encrypted'];

    public function getPasswordAttribute(): ?string
    {
        if (! $this->password_encrypted) return null;
        try {
            return Crypt::decryptString($this->password_encrypted);
        } catch (\Throwable) {
            return null;
        }
    }

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'password_generated_at' => 'datetime',
        ];
    }
}
