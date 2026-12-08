<?php

return [
    'root' => env('EDI_SFTP_ROOT', base_path('sftp/edi')),
    'group' => env('EDI_SFTP_GROUP', 'edi-transfer'),
    'sshd_config' => env('EDI_SFTP_SSHD_CONFIG', '/etc/ssh/sshd_config.d/tbs-edi-sftp.conf'),
];
