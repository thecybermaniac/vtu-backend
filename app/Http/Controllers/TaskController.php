<?php

namespace App\Http\Controllers;

use App\Services\WalletService;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TaskController extends Controller
{
    public function index(Request $request)
    {
        $tasks = $request->user()
            ->tasks()
            ->orderBy('status')
            ->orderBy('created_at')
            ->get();

        return response()->json(['tasks' => $tasks]);
    }

    public function complete(Request $request, int $id)
    {
        $user = $request->user();

        // One transaction: the task is only marked completed if the reward was
        // actually credited, and the row lock stops two parallel requests from
        // both seeing "pending" and paying the reward twice.
        $task = DB::transaction(function () use ($user, $id) {
            $task = $user->tasks()
                ->where('id', $id)
                ->where('status', 'pending')
                ->lockForUpdate()
                ->firstOrFail();

            $task->update([
                'status'       => 'completed',
                'completed_at' => now(),
            ]);

            if ($task->reward > 0) {
                WalletService::credit(
                    user: $user,
                    amountKobo: Money::toKobo($task->reward),
                    description: $task->title,
                    category: 'task_reward',
                    transactable: $task,
                    idempotencyKey: "task_reward:{$task->id}",
                );
            }

            return $task;
        });

        return response()->json([
            'message' => 'Task completed',
            'reward'  => $task->reward,
        ]);
    }
}
