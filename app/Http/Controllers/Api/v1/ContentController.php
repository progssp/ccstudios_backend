<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use App\Jobs\ProcessContentJob;
use App\Services\ContentPipelineService;
use App\Services\UpdateStatusService;
use App\Exceptions\GetResolutionException;
use App\Exceptions\CreatePlaylistException;
use App\Exceptions\UploadToBucketException;
use Illuminate\Support\Facades\Log;
use App\Models\CcstudiosContent;
use Exception;
use Cloudinary\Configuration\Configuration;
use Cloudinary\Api\Upload\UploadApi;

class ContentController extends Controller
{
    private ContentPipelineService $contentPipeline;
    private UpdateStatusService $update_status_service;
    

    public function __construct(ContentPipelineService $contentPipeline,UpdateStatusService $update_status_service)
    {
        $this->contentPipeline = $contentPipeline;
        $this->update_status_service = $update_status_service;;
    }

    public function generateSignature(Request $request){
        $type = $request->query('type', 'video');

        Configuration::instance(env('CLOUDINARY_URL'));
        $config = Configuration::instance();

        $cloudName = $config->cloud->cloudName;
        $apiKey = $config->cloud->apiKey;
        $api_Secret = env('CLOUDINARY_API_SECRET');

        $userId = Auth::user()->id;

        $timestamp = time();
        $webhook_url = route('webhooks.cloudinary');

        // Compress & resize thumbnails on upload (max 800px wide, auto quality, WebP/AVIF)
        if ($type === 'image') {
            $paramsToSign['timestamp'] = $timestamp;
            $paramsToSign['transformation'] = 'c_limit,w_800,q_auto,f_auto';
        }
        else{
            $paramsToSign = [
                'context' => "user_id={$userId}",
                'eager' => 'sp_auto/m3u8',
                'eager_async' => 'true',
                'eager_notification_url' => $webhook_url,
                'folder' => 'ccs_contents',
                'notification_url' => $webhook_url,
                'timestamp' => $timestamp,
            ];
        }

        $signParts = [];
        foreach($paramsToSign as $key => $value){
            $signParts[] = "$key=$value";
        }

        $stringToSign = implode('&',$signParts) . $api_Secret;
        
        $signature = sha1($stringToSign);

        return response()->json([
            'cloud_name' => env('CLOUDINARY_CLOUD_NAME'),
            'api_key' => env('CLOUDINARY_API_KEY'),
            'timestamp' => $timestamp,
            'signature' => $signature,
            'params' => $paramsToSign          
        ]);
    }

    public function handle_webhook(Request $request){
        
        // verify cloudinary webhook signature
        $payload = $request->getContent();
        Log::info("payload");
        Log::info($payload);
        $timestamp = $request->header('X-Cld-Timestamp');
        $signature = $request->header('X-Cld-Signature');
        $expected = sha1($payload . $timestamp . env('CLOUDINARY_API_SECRET'));

        if(!hash_equals($expected,(string) $signature)){
            Log::info('invalid signature');
            return response()->json([
                'msg' => 'invalid signature',
            ]);   
        }

        $data = $request->all();
        Log::info("all request data");
        Log::info($data);
        $type = $data['notification_type'] ?? '';
        $publicId = $data['public_id'] ?? null;

        if($type === "upload"){
            $this->contentPipeline->addContentInDatabase($data);

        }
        if($type === "eager"){
            $video = CcstudiosContent::where('cloudinary_public_id',$publicId)->first();
            if($video){
                $video->update(['video_status' => 'ready']);
                $this->update_status_service->update(
                    $video->user_id,
                    $video,
                    "successfully processed"
                );
            }
        }
        

        return response()->json([
            'status' => true,
            'msg' => 'got handle webhook',
        ]);
    }
    
    public function upload(Request $request){
                
        $validator = Validator::make($request->all(),[
            'actual_content' => 'required|file',
            // 'thumbnail' => 'required|file',
            // 'video_name' => 'required',
        ]);
        if($validator->fails()){
            return response()->json(['status'=>false,'errors'=>$validator->errors()]);
        }

        

       
        
        $data = $request->all();
        unset($data['actual_content']);
        unset($data['thumbnail']);
        $data['user'] = $request->user();

        $input_file_name = Str::random();
        
        $path = $request->file('actual_content')
        ->storeAs('uploads',$input_file_name.'.'.$request->file('actual_content')
        ->getClientOriginalExtension(),'local');
        
        $absInputDir = storage_path('app/private/'.$path);

        $outputDir = 'hls_outputs/'.$input_file_name;
        $absOutputDir = storage_path('app/private/'.$outputDir);
    
    

        ProcessContentJob::dispatch(
            $data,
            $input_file_name,
            $absInputDir,
            $absOutputDir
        );

        return response()->json([
            'status' => true,
            'msg' => 'uploaded',
            'input_file_name' => $input_file_name,
            'orig_file_path' => $absInputDir,
            'output_file_path' => $absOutputDir,
        ]);
       
    }

    public function edit_content(Request $request){
                
        $validator = Validator::make($request->all(),[
            'thumbnail' => 'nullable|string',
            'video_name' => 'required',
            'video_desc' => 'required',
        ]);
        if($validator->fails()){
            return response()->json(['status'=>false,'errors'=>$validator->errors()]);
        }

        $data = [
            'video_name' => $request->input('video_name'),
            'video_meta_details' => ['video_desc' => $request->input('video_desc')],
        ];
        if($request->filled('thumbnail')){
            $data['thumbnail'] = $request->input('thumbnail');
        }
        
        $content = CcstudiosContent::where('id',$request->input('video_id'))->first();
        $content->update($data);

        return response()->json([
            'status' => true,
            'msg' => 'Data saved',
        ]);
    }

    public function delete_content(Request $request){
        
        $content = CcstudiosContent::where('id',$request->input('video_id'))->first();
        $content->delete();

        return response()->json([
            'status' => true,
            'msg' => 'Data deleted',
        ]);
    }

    public function get_all_content(Request $request){
        if($request->input('vid_to_leave') !== null){
            $result = CcstudiosContent::where('video_name_identifier','not like',$request->input('vid_to_leave'))->orderBy('id','DESC')->get();
            return response()->json(['status' => true,'content'=>$result]);
        }
        else{
            $result = CcstudiosContent::orderBy('id')->get();
            return response()->json(['status' => true,'content'=>$result]);
        }
    }

    public function get_user_content(Request $request){
        if($request->input('vid_to_leave') !== null){
            $result = CcstudiosContent::where('video_name_identifier','not like',$request->input('vid_to_leave'))->orderBy('id','DESC')->get();
            return response()->json(['status' => true,'content'=>$result]);
        }
        else{
            $result = CcstudiosContent::where('user_id',$request->user()->id)
            ->orderBy('id')->get();
            return response()->json(['status' => true,'content'=>$result]);
        }
    }

    public function load_content_details(Request $request){
        $validator = Validator::make($request->all(),[
            'video_name_identifier' => 'required',
        ]);
        if($validator->fails()){
            return response()->json(['status'=>false,'errors'=>$validator->errors()]);
        }
        
        $result = CcstudiosContent::where('video_name_identifier','like',$request->input('video_name_identifier'))->first();
        return response()->json(['status' => true,'data'=>$result]);
       
    }

    
}
