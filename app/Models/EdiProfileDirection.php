<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EdiProfileDirection extends Model
{
    protected $table = 'edi_profile_directions';
    protected $primaryKey = 'direction_id';

    protected $fillable = [
        'profile_id', 'direction', 'file_type', 'filename_pattern', 'filename_direction_code', 'sample_filename', 'sample_content',
        'template_text', 'interchange_counter_prefix', 'message_counter_prefix', 'counter_padding', 'mapping_suggestions', 'mappings', 'structure_analysis',
    ];

    protected function casts(): array
    {
        return [
            'mapping_suggestions' => 'array',
            'mappings' => 'array',
            'structure_analysis' => 'array',
            'counter_padding' => 'integer',
        ];
    }
}
