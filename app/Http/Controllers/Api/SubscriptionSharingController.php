<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SubscriptionGroup;
use App\Models\SubscriptionGroupMember;
use App\Models\User;
use App\Services\DeviceAccessPolicy;
use App\Services\DeviceSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SubscriptionSharingController extends Controller
{
    public function index(Request $request, DeviceAccessPolicy $policy)
    {
        $user = $request->user();
        $group = SubscriptionGroup::with('members.user')->where('owner_user_id', $user->id)->first();
        $member = SubscriptionGroupMember::with('group.owner')->where('user_id', $user->id)->first();
        $cap = $policy->capabilities($user);

        return response()->json(['data' => [
            'enabled' => (bool) app(DeviceSettings::class)->get('sharing_enabled'),
            'can_invite' => $cap['subscription_sharing_enabled'], 'max_shared_members' => $cap['max_shared_members'],
            'members' => $group?->members->map(fn ($m) => ['id' => $m->id, 'name' => $m->user->name, 'status' => $m->status, 'expires_at' => $m->expires_at?->toIso8601String()]) ?? [],
            'invitation' => $member ? ['id' => $member->id, 'owner_name' => $member->group->owner->name, 'status' => $member->status,
                'active_entitlement' => $cap['shared_subscription'], 'expires_at' => $member->expires_at?->toIso8601String()] : null,
        ]]);
    }

    public function invite(Request $request, DeviceAccessPolicy $policy)
    {
        $data = $request->validate(['email' => 'required|email|max:255']);

        return DB::transaction(function () use ($request, $data, $policy) {
            $owner = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            $cap = $policy->capabilities($owner);
            if (! $cap['subscription_sharing_enabled']) {
                DeviceAccessPolicy::fail('SHARING_NOT_ALLOWED', 'Your active plan does not include subscription sharing.', 403);
            }
            $invitee = User::where('email', trim($data['email']))->lockForUpdate()->first();
            if (! $invitee || $invitee->id === $owner->id) {
                DeviceAccessPolicy::fail('SHARING_INVITEE_INVALID', 'Enter another NaraBox account email.', 422);
            }
            $group = SubscriptionGroup::firstOrCreate(['owner_user_id' => $owner->id], ['user_subscription_id' => $policy->directSubscription($owner)?->id]);
            $group->members()->where('status', 'INVITED')->where('expires_at', '<=', now())->delete();
            if ($group->members()->count() >= $cap['max_shared_members']) {
                DeviceAccessPolicy::fail('SHARED_MEMBER_LIMIT_REACHED', 'All sharing places are in use. Remove a member first.');
            }
            // Invitations are in-app and addressed to an existing account. No
            // transferable bearer invite links or copied authentication tokens.
            SubscriptionGroupMember::where('user_id', $invitee->id)->where('status', 'INVITED')->where('expires_at', '<=', now())->delete();
            if (SubscriptionGroupMember::where('user_id', $invitee->id)->exists()) {
                DeviceAccessPolicy::fail('SHARING_INVITEE_UNAVAILABLE', 'This account already has a sharing invitation or membership.');
            }
            SubscriptionGroupMember::create(['subscription_group_id' => $group->id, 'user_id' => $invitee->id, 'expires_at' => now()->addDays(7)]);

            return response()->json(['message' => 'Invitation ready. Ask them to open Devices & Pairing → Subscription Sharing.']);
        }, 3);
    }

    public function accept(Request $request, int $id, DeviceAccessPolicy $policy)
    {
        return DB::transaction(function () use ($request, $id, $policy) {
            $member = SubscriptionGroupMember::with('group.owner')->where('user_id', $request->user()->id)->findOrFail($id);
            User::whereKey($member->group->owner_user_id)->lockForUpdate()->firstOrFail();
            $member->refresh();
            if ($member->status !== 'INVITED' || $member->expires_at?->isPast()) {
                DeviceAccessPolicy::fail('SHARING_INVITATION_EXPIRED', 'This invitation is no longer available.', 410);
            }
            $cap = $policy->capabilities($member->group->owner);
            if (! $cap['subscription_sharing_enabled'] || $member->group->status !== 'ACTIVE') {
                DeviceAccessPolicy::fail('SHARING_NOT_ALLOWED', 'The owner needs an eligible active subscription.', 403);
            }
            if ($member->group->members()->where('status', 'ACTIVE')->count() >= $cap['max_shared_members']) {
                DeviceAccessPolicy::fail('SHARED_MEMBER_LIMIT_REACHED', 'All sharing places are in use.');
            }
            $member->update(['status' => 'ACTIVE', 'joined_at' => now(), 'expires_at' => null]);

            return response()->json(['message' => 'Subscription connected. Your account stays independent.']);
        }, 3);
    }

    public function remove(Request $request, int $id)
    {
        $member = SubscriptionGroupMember::with('group')->findOrFail($id);
        abort_unless($member->user_id === $request->user()->id || $member->group->owner_user_id === $request->user()->id, 404);
        DB::transaction(function () use ($member) {
            User::whereKey($member->group->owner_user_id)->lockForUpdate()->firstOrFail();
            $member->delete();
        });

        return response()->json(['message' => 'Sharing removed.']);
    }
}
