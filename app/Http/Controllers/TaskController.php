<?php

namespace App\Http\Controllers;

use App\Services\WalletService;
use Illuminate\Http\Request;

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
        $task = $request->user()
            ->tasks()
            ->where('id', $id)
            ->where('status', 'pending')
            ->firstOrFail();

        $task->update([
            'status'       => 'completed',
            'completed_at' => now(),
        ]);

        if ($task->reward > 0) {
            WalletService::credit(
                user: $request->user(),
                amount: (float) $task->reward,
                description: $task->title,
                category: 'task_reward',
                transactable: $task,
            );
        }

        return response()->json([
            'message' => 'Task completed',
            'reward'  => $task->reward,
        ]);
    }
}