<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Assistant conversations. Messages keep the model's tool calls so a conversation can be replayed; actions wait for a human decision. */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('chat_conversations', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('organization_id')->constrained();
            $t->foreignId('user_id')->constrained('users');
            $t->string('title', 120)->default('New chat');
            $t->timestampTz('created_at');
            $t->timestampTz('updated_at');
            $t->index(['organization_id', 'user_id', 'updated_at']);
        });
        Schema::create('chat_messages', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('conversation_id')->constrained('chat_conversations')->cascadeOnDelete();
            $t->string('role', 12);
            $t->text('content')->nullable();
            $t->jsonb('tool_calls')->nullable();
            $t->string('tool_call_id', 80)->nullable();
            $t->timestampTz('created_at');
            $t->index(['conversation_id', 'id']);
        });
        Schema::create('chat_actions', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignId('conversation_id')->constrained('chat_conversations')->cascadeOnDelete();
            $t->foreignId('message_id')->nullable()->constrained('chat_messages')->nullOnDelete();
            $t->string('method', 8);
            $t->string('path', 300);
            $t->jsonb('body')->nullable();
            $t->string('summary', 300);
            $t->string('status', 12)->default('pending');
            $t->unsignedSmallInteger('result_status')->nullable();
            $t->string('result_note', 400)->nullable();
            $t->timestampTz('created_at');
            $t->timestampTz('resolved_at')->nullable();
            $t->index(['conversation_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_actions');
        Schema::dropIfExists('chat_messages');
        Schema::dropIfExists('chat_conversations');
    }
};
