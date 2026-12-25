<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Override;

#[Fillable(['user_id', 'cloudinary_public_id', 'video_name','video_name_identifier','video_stream_path','video_status','video_meta_details','thumbnail'])]

class CcstudiosContent extends Model
{
    use SoftDeletes;
    #[Override]
    protected function casts()
    {
        return ['video_meta_details' => 'array'];
    }

    public function getStreamUrlAttribute(){
        $supabase_url = env('SUPABASE_URL');
        return "${supabase_url}/storage/v1/object/public/ccstudios_stream_bucket/{$this->stream_path}";
    }
}
