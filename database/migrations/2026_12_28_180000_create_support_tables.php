<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Support tickets and their messages. SupportService is the only
     * intended writer; messages are append-only and nothing is deleted.
     */
    public function up(): void
    {
        Schema::create('support_tickets', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignId('user_id');
            $table->string('category', 20);
            $table->string('subject', 120);

            // open: waiting for staff. answered: staff replied, waiting for
            // the user. closed: solved or closed by staff.
            $table->string('status', 20)->default('open');

            // Optional link to one of the user's own items. Checked to
            // belong to the user when the ticket is opened.
            $table->string('linked_type', 20)->nullable();
            $table->string('linked_id', 26)->nullable();

            $table->foreignId('assigned_to')->nullable();
            $table->timestamp('assigned_at')->nullable();
            $table->timestamp('last_user_message_at')->nullable();
            $table->timestamp('last_staff_message_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable();
            $table->timestamps();

            $table->index(['status', 'last_user_message_at']);
            $table->index(['user_id', 'created_at']);
            $table->index(['assigned_to', 'status']);
            $table->index(['linked_type', 'linked_id']);

            $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('assigned_to')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('closed_by')->references('id')->on('users')->restrictOnDelete();
        });

        Schema::create('support_messages', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('ticket_id');
            $table->foreignId('author_id');

            // user / staff: part of the conversation the user sees.
            // note: staff-only internal note, never shown to the user.
            $table->string('kind', 10);
            $table->text('body');
            $table->string('attachment_path', 255)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['ticket_id', 'created_at']);

            $table->foreign('ticket_id')->references('id')->on('support_tickets')->restrictOnDelete();
            $table->foreign('author_id')->references('id')->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('support_messages');
        Schema::dropIfExists('support_tickets');
    }
};
