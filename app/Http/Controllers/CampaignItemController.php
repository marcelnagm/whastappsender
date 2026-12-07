<?php

namespace App\Http\Controllers;

use App\Jobs\GenerateCampaignItemJobsJob;
use App\Models\CampaignItem;
use App\Models\Contact;
use App\Models\Campaign;
use App\Models\WhatsappJob;
use App\Notifications\CampaignItemGenerationStatus;
use App\WhastappService;
use Illuminate\Http\Request;
use Auth;
use Illuminate\Support\Facades\Storage;
use Image;
use League\Flysystem\UnixVisibility\PortableVisibilityConverter;



/**
 * Class CampaignItemController
 * @package App\Http\Controllers
 */
class CampaignItemController extends Controller
{
    use \App\Http\Controllers\Concerns\ChecksOwnership;

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {

        $campaignItems = CampaignItem::where('user_id', Auth::user()->id)->with(['user', 'campaign'])->paginate();


        return view('campaign-item.index', compact('campaignItems'))
            ->with('i', (request()->input('page', 1) - 1) * $campaignItems->perPage());
    }


    public function index_campaign($campaign)
    {
        $campaignItems = CampaignItem::where('user_id', Auth::user()->id)
            ->where('campaign_id', $campaign)->paginate();

        return view('campaign-item.index', compact('campaignItems'))
            ->with('i', (request()->input('page', 1) - 1) * $campaignItems->perPage());
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */

    public function create()
    {
        $campaignItem = new CampaignItem();
        $campaigns = Campaign::where('user_id', Auth::user()->id)->pluck('name', 'id')->toArray();
        return view('campaign-item.create', compact('campaignItem', 'campaigns'));
    }


    public function store(Request $request)
    {
        $request->validate(array_merge(CampaignItem::$rules, [
            'file_upload' => CampaignItem::uploadRule(),
            'image_url' => ['nullable', 'url', 'max:2000', 'regex:#^https?://#i'], // never javascript: or data: (it is rendered as a link)
        ]));

        $this->ownedCampaignId($request->input('campaign_id'));
        $data = $request->all();
        $data['user_id'] = Auth::id();
        $data['welcome_enabled'] = $request->boolean('welcome_enabled');
        if ($data['welcome_enabled']) {
            app(\App\Services\Billing\Entitlements::class)->authorizeFeature(Auth::user(), 'welcome_campaign');
        }

        // Default image field from URL when no upload
        $data['image'] = $request->input('image_url');

        // 1. Create row first to obtain id
        $campaignItem = CampaignItem::create($data);

        // 2. Optional file upload
        if ($request->hasFile('file_upload')) {
            $file = $request->file('file_upload');
            $extension = $file->getClientOriginalExtension();

            // Path pattern: ads/{campaign_id}/{item_id}.{ext}
            $path = "ads/{$campaignItem->campaign_id}/{$campaignItem->id}.{$extension}";

            // Upload to MinIO (disk name from config/filesystems.php, often 's3')
            Storage::disk('s3')->put($path, file_get_contents($file));

            // Persist public/minio URL (or relative path, depending on driver)
            $campaignItem->update(['image' => Storage::disk('s3')->url($path)]);
        }

        return redirect()->route('campaign-items.index')->with('success', __('Item created successfully.'));
    }

    /**
     * Display the specified resource.
     *
     * @param  int $id
     * @return \Illuminate\Http\Response
     */
    public function send($id)
    {

        return $this->generateAll($id);
    }

    public function show($id)
    {
        $campaignItem = $this->owned(CampaignItem::find($id));

        return view('campaign-item.show', compact('campaignItem'));
    }

    public function generateAll($id)
    {
        $campaignItem = CampaignItem::select('id', 'user_id', 'name', 'approval_status', 'audience', 'audience_count')->findOrFail($id);
        abort_unless((int) $campaignItem->user_id === (int) Auth::id() || Auth::user()->isAdmin(), 403);

        $approval = app(\App\Services\Campaigns\CampaignApproval::class);
        if ($blocked = $approval->launchBlocker($campaignItem)) {
            return redirect()->back()->with('error', $blocked);
        }

        // 1. Count eligible contacts: the audience chosen for this message, or everyone when none was chosen (single query)
        $totalContatos = $campaignItem->audience
            ? app(\App\Services\Campaigns\CampaignAudience::class)->count((int) $campaignItem->user_id, $campaignItem->audience)['total']
            : Contact::where('user_id', $campaignItem->user_id)->withConsent((int) $campaignItem->user_id)->whereNull('ignore_me')->count();

        if ($totalContatos === 0) {
            return redirect()->back()->with('error', __('No validated contacts found for this user.'));
        }

        $approval->markLaunched($campaignItem);

        // 2. Async job on default queue to materialize send rows
        GenerateCampaignItemJobsJob::dispatch((int) $id)->onQueue('default');
        Auth::user()->notify(new CampaignItemGenerationStatus(
            (int) $campaignItem->id,
            (string) $campaignItem->name,
            'started'
        ));

        return redirect()->route('campaign-items.index')
            ->with('success', __('Started generation of :count send job(s) in the background.', ['count' => $totalContatos]));
    }

    public function generate($id)
    {

        $campaignItem = $this->owned(CampaignItem::find($id)); // it used to take any id, of any account
        $job = new WhatsappJob();
        $job->endpoint = config('whatsapp.protocol') . '://' . config('whatsapp.url') . ':' . config('whatsapp.port') . $campaignItem->getOperation();
        $job->payload = $campaignItem->generate(config('whatsapp.contact_test'));
        $job->campaign_id = $campaignItem->campaign_id;
        $job->campaign_item_id = $campaignItem->id;
        $job->user_id = Auth::user()->id;
        $job->save();
        return view('campaign-item.show', compact('campaignItem'));
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int $id
     * @return \Illuminate\Http\Response
     */
    public function edit($id)
    {
        $campaignItem = $this->owned(CampaignItem::find($id));
        $campaigns = Campaign::where('user_id', Auth::user()->id)->pluck('name', 'id')->toArray();

        return view('campaign-item.edit', compact('campaignItem', 'campaigns'));
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request $request
     * @param  CampaignItem $campaignItem
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, CampaignItem $campaignItem)
    {
        $request->validate(array_merge(CampaignItem::$rules, [
            'file_upload' => CampaignItem::uploadRule(),
            'image_url' => ['nullable', 'url', 'max:2000', 'regex:#^https?://#i'], // never javascript: or data: (it is rendered as a link)
        ]));

        $this->owned($campaignItem);
        $this->ownedCampaignId($request->input('campaign_id'));
        $data = $request->all();
        $data['user_id'] = $campaignItem->user_id; // the owner never changes through a form
        $data['welcome_enabled'] = $request->boolean('welcome_enabled');
        if ($data['welcome_enabled']) {
            app(\App\Services\Billing\Entitlements::class)->authorizeFeature(Auth::user(), 'welcome_campaign');
        }

        if ($request->hasFile('file_upload')) {
            // 1. Remove previous MinIO object when replacing upload
            if ($campaignItem->image && !filter_var($campaignItem->image, FILTER_VALIDATE_URL)) {
                // Derive object key from stored URL (adjust if your MinIO URL shape differs)
                $oldPath = parse_url($campaignItem->image, PHP_URL_PATH);
                $oldPath = ltrim($oldPath, '/ads/'); // Depends on how MinIO returns URLs
                Storage::disk('s3')->delete("ads/{$campaignItem->campaign_id}/" . basename($campaignItem->image));
            }

            // 2. New upload
            $file = $request->file('file_upload');
            $extension = $file->getClientOriginalExtension();
            $path = "ads/{$campaignItem->campaign_id}/{$campaignItem->id}.{$extension}";

            Storage::disk('s3')->put($path, file_get_contents($file));
            $data['image'] = Storage::disk('s3')->url($path);
        } else {
            // No new file — keep URL field
            $data['image'] = $request->input('image_url') ?? $campaignItem->image;
        }

        $campaignItem->update($data);

        return redirect()->route('campaign-items.index')->with('success', __('Item updated successfully.'));
    }

    /**
     * @param int $id
     * @return \Illuminate\Http\RedirectResponse
     * @throws \Exception
     */

    public function destroy($id)
    {
        $campaignItem = $this->owned(CampaignItem::find($id));

        try {
            $campaignItem->delete();

            return redirect()->route('campaign-items.index')
                ->with('success', __('Item removed successfully.'));
        } catch (\Exception $e) {
            return redirect()->route('campaign-items.index')
                ->with('error', __('Delete error:') . ' ' . $e->getMessage());
        }
    }
}
