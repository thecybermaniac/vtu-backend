<?php

use App\Models\Transaction;
use App\Models\User;
use App\Models\UserTask;
use App\Services\NotificationService;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->mock(NotificationService::class)->shouldReceive('send')->andReturnNull();
    $this->user = User::factory()->create();
    Sanctum::actingAs($this->user);
});

function rewardTask(User $user, string $reward = '100.00'): UserTask
{
    return UserTask::create([
        'user_id' => $user->id, 'title' => 'Welcome Bonus', 'description' => 'x', 'icon' => 'gift',
        'link' => '/rewards', 'type' => 'welcome_bonus', 'reward' => $reward, 'status' => 'pending',
    ]);
}

it('credits the reward once and marks the task completed', function () {
    $task = rewardTask($this->user);

    $this->postJson("/api/tasks/{$task->id}/complete")->assertOk();

    expect($this->user->fresh()->balance_kobo)->toBe(10_000)
        ->and($task->fresh()->status)->toBe('completed')
        ->and(Transaction::where('category', 'task_reward')->count())->toBe(1);
});

it('does not pay a completed task a second time', function () {
    $task = rewardTask($this->user);

    $this->postJson("/api/tasks/{$task->id}/complete")->assertOk();
    $this->postJson("/api/tasks/{$task->id}/complete")->assertNotFound();

    expect($this->user->fresh()->balance_kobo)->toBe(10_000);
});

it('pays a task reward at most once even if the task row is reset to pending', function () {
    $task = rewardTask($this->user);

    $this->postJson("/api/tasks/{$task->id}/complete")->assertOk();
    UserTask::whereKey($task->id)->update(['status' => 'pending']); // simulate a race / data bug

    $this->postJson("/api/tasks/{$task->id}/complete")->assertOk();

    expect($this->user->fresh()->balance_kobo)->toBe(10_000)
        ->and(Transaction::where('category', 'task_reward')->count())->toBe(1);
});

it('cannot complete another user\'s task', function () {
    $other = User::factory()->create();
    $task = rewardTask($other);

    $this->postJson("/api/tasks/{$task->id}/complete")->assertNotFound();

    expect($other->fresh()->balance_kobo)->toBe(0);
});
