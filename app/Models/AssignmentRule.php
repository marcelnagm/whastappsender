<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AssignmentRule extends Model
{
    protected $table = 'assignment_rules';
    protected $fillable = ['user_id','name','active','priority','match_channel','match_prefix','match_source','strategy','agents','fallback_hours','pointer','match_regions','region_field','match_segment_id','match_min_value','match_max_value'];
    protected $casts = ['agents'=>'array','active'=>'boolean','match_regions'=>'array'];
}
