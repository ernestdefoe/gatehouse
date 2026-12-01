<?php

/*
 * Gatehouse — approve new members before they get in.
 */

use ErnestDefoe\Gatehouse\Access\ApplicantPolicy;
use ErnestDefoe\Gatehouse\Access\LockOutApplicants;
use ErnestDefoe\Gatehouse\Access\ScopeApplicantVisibility;
use ErnestDefoe\Gatehouse\Api\ForumResourceFields;
use ErnestDefoe\Gatehouse\Api\Resource\ApplicantResource;
use ErnestDefoe\Gatehouse\Api\UserResourceFields;
use ErnestDefoe\Gatehouse\Applicant;
use ErnestDefoe\Gatehouse\BlockSignIn;
use ErnestDefoe\Gatehouse\Listener\HoldNewMember;
use ErnestDefoe\Gatehouse\Listener\HoldOnEmailChange;
use ErnestDefoe\Gatehouse\Listener\RefuseSignUp;
use ErnestDefoe\Gatehouse\Listener\RemoveFromQueue;
use ErnestDefoe\Gatehouse\Notification\ApplicantBlueprint;
use Flarum\Api\Resource\ForumResource;
use Flarum\Api\Resource\UserResource;
use Flarum\Extend;
use Flarum\User\Event\Deleted;
use Flarum\User\Event\EmailChangeRequested;
use Flarum\User\Event\Registered;
use Flarum\User\Event\Saving;
use Flarum\User\User;

return [
    (new Extend\Frontend('forum'))
        ->js(__DIR__.'/js/dist/forum.js')
        ->css(__DIR__.'/less/forum.less')
        /*
         * The queue, for everyone who may decide. 🚨 Not /applicants: realtime
         * setups proxy `location /app` (no slash) to the websocket server, and
         * nginx prefix-matches /applicants into it, a bare 404.
         */
        ->route('/gatehouse', 'gatehouse.applicants'),

    (new Extend\Frontend('admin'))
        ->js(__DIR__.'/js/dist/admin.js')
        ->css(__DIR__.'/less/admin.less'),

    new Extend\Locales(__DIR__.'/locale'),

    (new Extend\View())
        ->namespace('ernestdefoe-gatehouse', __DIR__.'/views'),

    (new Extend\Settings())
        ->default('ernestdefoe-gatehouse.enabled', false),

    // Hold the activation link back from applicants until they are approved.
    (new Extend\ServiceProvider())
        ->register(\ErnestDefoe\Gatehouse\Provider::class),

    (new Extend\Event())
        ->listen(Registered::class, HoldNewMember::class)
        ->listen(EmailChangeRequested::class, HoldOnEmailChange::class)
        ->listen(Saving::class, RefuseSignUp::class)
        ->listen(Deleted::class, RemoveFromQueue::class),

    (new Extend\Auth())
        ->addPasswordChecker('gatehouse', BlockSignIn::class),

    (new Extend\Model(User::class))
        ->hasOne('gatehouseApplicant', Applicant::class, 'user_id'),

    // 🚨 The real lock: while waiting or declined, a member has a guest's permissions.
    (new Extend\User())
        ->permissionGroups(LockOutApplicants::class),

    (new Extend\Notification())
        ->type(ApplicantBlueprint::class, ['alert', 'email']),

    // The queue, as a JSON:API resource, for those who may decide (ScopeApplicantVisibility).
    new Extend\ApiResource(ApplicantResource::class),

    (new Extend\ModelVisibility(Applicant::class))
        ->scope(ScopeApplicantVisibility::class),

    (new Extend\Policy())
        ->modelPolicy(Applicant::class, ApplicantPolicy::class),

    (new Extend\ApiResource(ForumResource::class))
        ->fields(ForumResourceFields::class),

    (new Extend\ApiResource(UserResource::class))
        ->fields(UserResourceFields::class),

    // Listeners written for the old Ernestdefoe\Gatehouse\ spelling (before 1.5.1) still hear each event once.
    (new \Flarum\Extend\Event())
        ->listen(\ErnestDefoe\Gatehouse\Event\Approved::class, \ErnestDefoe\Gatehouse\Listener\OldEventNames::class),
];
