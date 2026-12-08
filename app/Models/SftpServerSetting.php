<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SftpServerSetting extends Model
{
    protected $table = 'sftp_server_settings';
    protected $primaryKey = 'setting_id';
    protected $fillable = ['port'];
}
