<?php

namespace App\Services;

use App\Models\User;
use App\Models\UserTask;

class TaskService
{
    // ── Task definitions ──────────────────────────────────────────────────
    public static function seedOnboardingTasks(User $user): void
    {
        $tasks = [
            [
                'title'       => 'Welcome Bonus',
                'description' => 'Claim your ₦100 welcome bonus for joining uTill.',
                'icon'        => 'gift',
                'link'        => '/rewards',
                'type'        => 'welcome_bonus',
                'reward'      => 100.00,
                'status'      => 'pending',
            ],
            [
                'title'       => 'Verify Your Email',
                'description' => 'Verify your email address to secure your account.',
                'icon'        => 'mail',
                'link'        => '/profile/verify-email',
                'type'        => 'email_verification',
                'reward'      => 0.00,
                'status'      => 'pending',
            ],
        ];

        foreach ($tasks as $task) {
            // Guard against duplicates if onboarding is ever re-triggered
            UserTask::firstOrCreate(
                ['user_id' => $user->id, 'type' => $task['type']],
                $task + ['user_id' => $user->id],
            );
        }
    }
}
