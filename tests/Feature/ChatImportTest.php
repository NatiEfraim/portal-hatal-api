<?php

namespace Tests\Feature;

use App\Enums\ChatEmojiEnum;
use App\Enums\FileTypeEnum;
use App\Enums\Role;
use App\Enums\TicketStatusEnum;
use App\Models\ArchiveItem;
use App\Models\ChatMention;
use App\Models\ChatReaction;
use App\Models\File;
use App\Models\Task;
use App\Models\TaskNote;
use App\Models\Ticket;
use App\Models\TicketNote;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\Passport;
use Tests\TestCase;

/** The chat format of the app's exports (tasks.example.json, tickets.example.json): tickets, reactions, mentions, replies, deleted messages, voice. */
class ChatImportTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/users/testing-import-tasks';

    private const TICKET = 'fffbb840-ff69-4953-90b7-593c4114f24f';
    private const TICKET_MESSAGE = '3d2f9409-4bb4-4838-a691-7f05004226b2';
    private const TASK = '3d16ca05-2652-4656-99c0-72d0b041e3f5';
    private const TASK_MESSAGE = '91618cff-c718-4013-a44b-885340a4b704';
    private const DELETED_MESSAGE = 'a1b2c3d4-0000-4000-8000-000000000001';
    private const VOICE = 'a1b2c3d4-0000-4000-8000-000000000003';
    private const PDF = '7591efa8-c586-4448-819f-7e1184bad2ca';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'filesystems.storage_service' => 'minio',
            'filesystems.disks.digital-hatch.host' => 'ftp.test',
            'services.digital-hatch.disk' => 'digital-hatch',
            'services.digital-hatch.import_path' => 'outbox',
            'services.digital-hatch.import_files_path' => 'outbox',
            'services.digital-hatch.delete_after_import' => true,
        ]);
        Storage::fake('minio');
        Storage::fake('digital-hatch');
    }

    private function fixture(string $name): string
    {
        return file_get_contents(base_path("tests/Fixtures/{$name}.example.json"));
    }

    private function upload(string $name): void
    {
        Storage::disk('minio')->put("import-jsons/{$name}.json", $this->fixture($name));
    }

    private function actAsAdmin(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);
        $admin = User::create(['personal_number' => '1000001', 'full_name' => 'admin']);
        $admin->assignRole(Role::ADMIN);
        Passport::actingAs($admin);
    }

    // the files in a bucket folder, without the folder placeholder
    private function filesIn(string $folder): array
    {
        return array_values(array_filter(Storage::disk('minio')->files($folder), fn ($path) => !str_starts_with(basename($path), '.')));
    }

    public function test_every_emoji_goes_to_its_token_and_back(): void
    {
        foreach (ChatEmojiEnum::cases() as $emoji) {
            $this->assertSame($emoji, ChatEmojiEnum::tryFromHatchText($emoji->hatchText()));
            $this->assertSame("שלום {$emoji->value}!", ChatEmojiEnum::fromHatchText("שלום {$emoji->hatchText()}!"));
        }

        $this->assertNull(ChatEmojiEnum::tryFromHatchText('[לא קיים]'));
        $this->assertSame('נשאר [לא קיים] כמו שהוא', ChatEmojiEnum::fromHatchText('נשאר [לא קיים] כמו שהוא'));
        $this->assertNull(ChatEmojiEnum::fromHatchText(null));
    }

    public function test_it_imports_the_tickets_export_with_their_chat(): void
    {
        $this->upload('tickets');

        $this->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('data.imported', 2)
            ->assertJsonPath('data.files.0.kind', 'tickets')
            ->assertJsonPath('data.tasks', [])
            ->assertJsonCount(2, 'data.tickets')
            ->assertJsonPath('data.tickets.0.serial_number', 'PH120')
            ->assertJsonPath('data.tickets.0.notes', 7);

        $this->assertSame(0, Task::count());
        $this->assertSame(2, Ticket::count());
        $this->assertSame([], $this->filesIn('import-jsons'));
        $this->assertCount(1, $this->filesIn('loaded-jsons'));

        $ticket = Ticket::where('uuid', self::TICKET)->sole();
        $this->assertSame('PH120', $ticket->serial_number);
        $this->assertSame(TicketStatusEnum::CLOSED, $ticket->status);
        $this->assertSame('474977860', $ticket->user->personal_id);
        $this->assertSame('2026-11-19 13:31:48', $ticket->closed_at->utc()->toDateTimeString());
        $this->assertSame(7, $ticket->notes()->count());

        $message = TicketNote::where('uuid', self::TICKET_MESSAGE)->sole();
        $this->assertSame('@יזהר קנייבסקי שלום, יש לי שאלה (בדיקה)? [לייק]', $message->note, 'the text is saved as it arrived');
        $this->assertNotNull($message->edited_at);
        $this->assertSame(['[לב]', '[וי]'], $message->reactions()->orderBy('id')->pluck('emoji')->all());
        $this->assertSame(['8123456', '474977860'], $message->reactions()->orderBy('id')->get()->map(fn ($reaction) => $reaction->user->personal_id)->all());
        $this->assertSame(['474977860'], $message->mentions->map(fn ($mention) => $mention->user->personal_id)->all());

        $voice = File::where('uuid', self::VOICE)->sole();
        $this->assertSame(FileTypeEnum::TICKET_NOTE_FILE->value, $voice->type);
        $this->assertSame(12, $voice->duration);
        $this->assertTrue($voice->fileable->mentions_all);
        $this->assertTrue($voice->fileable->is($ticket->notes()->where('uuid', 'a1b2c3d4-0000-4000-8000-000000000002')->sole()));
    }

    public function test_a_closed_ticket_is_shown_in_the_web_archive_with_emojis(): void
    {
        $this->upload('tickets');
        $this->getJson(self::URL)->assertOk();
        $this->actAsAdmin();

        $items = $this->getJson('/api/archive?type=ticket')->assertOk()->assertJsonCount(2, 'data')->json('data');
        $item = collect($items)->firstWhere('original_uuid', self::TICKET);

        $this->assertSame(['app', 'ticket', 'closed', 'פנייה PH120 - יזהר קנייבסקי'], [$item['source'], $item['type'], $item['reason'], $item['title']]);
        $this->assertSame('@יזהר קנייבסקי שלום, יש לי שאלה (בדיקה)? 👍', $item['description'], 'the first message a user wrote');
        $this->assertSame('PH120', $item['payload']['serial_number']);
        $this->assertSame('יזהר קנייבסקי', $item['payload']['user']);

        $chat = $item['payload']['chat'];
        $this->assertCount(7, $chat);
        $this->assertSame(['המערכת', true, 'הפנייה נפתחה'], [$chat[0]['who'], $chat[0]['system'], $chat[0]['text']]);

        $message = $chat[1];
        $this->assertSame('@יזהר קנייבסקי שלום, יש לי שאלה (בדיקה)? 👍', $message['text']);
        $this->assertSame([
            ['emoji' => '❤️', 'who' => 'ישראל ישראלי'],
            ['emoji' => '✅', 'who' => 'יזהר קנייבסקי'],
        ], $message['reactions']);
        $this->assertSame(['יזהר קנייבסקי'], $message['mentions']);
        $this->assertFalse($message['mentions_all']);
        $this->assertNotNull($message['edited_at']);
        $this->assertNull($message['deleted_at']);

        $voice = $chat[6];
        $this->assertTrue($voice['mentions_all']);
        $this->assertSame(['voice.m4a', true, 12, false], [
            $voice['attachments'][0]['name'],
            $voice['attachments'][0]['is_voice'],
            $voice['attachments'][0]['duration'],
            $voice['attachments'][0]['imported'],
        ]);
    }

    public function test_only_admins_see_tickets_in_the_archive(): void
    {
        $this->upload('tickets');
        $this->getJson(self::URL)->assertOk();

        $this->seed(RoleAndPermissionSeeder::class);
        $viewer = User::create(['personal_number' => '1000002', 'full_name' => 'viewer']);
        $viewer->assignRole(Role::ARCHIVE_VIEWER);
        Passport::actingAs($viewer);

        $this->getJson('/api/archive')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_a_ticket_closed_again_replaces_the_one_saved_before(): void
    {
        $this->upload('tickets');
        $this->getJson(self::URL)->assertOk();

        $export = json_decode($this->fixture('tickets'), true);
        $export['tickets'] = [$export['tickets'][0]];
        $export['tickets'][0]['closed_at'] = '2026-11-20 10:00:00';
        $export['tickets'][0]['notes'][1]['reactions'] = [$export['tickets'][0]['notes'][1]['reactions'][1]];
        $export['tickets'][0]['notes'][1]['mentions'] = [];
        $export['tickets'][0]['notes'][] = [
            'uuid' => 'eeeeeeee-0000-4000-8000-000000000001',
            'note' => 'תשובה נוספת',
            'actor_type' => 'user',
            'user' => $export['tickets'][0]['user'],
            'reply_to' => self::TICKET_MESSAGE,
            'edited_at' => null,
            'deleted_at' => null,
            'deleted_by' => null,
            'reactions' => [],
            'mentions' => [],
            'mentions_all' => false,
            'files' => [],
            'created_at' => '2026-11-20 09:59:00',
        ];
        Storage::disk('minio')->put('import-jsons/tickets_again.json', json_encode($export, JSON_UNESCAPED_UNICODE));

        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.imported', 0)->assertJsonPath('data.skipped', 1);

        $this->assertSame(2, Ticket::count());
        $ticket = Ticket::where('uuid', self::TICKET)->sole();
        $this->assertSame('2026-11-20 10:00:00', $ticket->closed_at->utc()->toDateTimeString());
        $this->assertSame(8, $ticket->notes()->count());
        $this->assertSame(1, ChatReaction::count(), 'the reactions of the export replace the saved ones');
        $this->assertSame(0, ChatMention::count());

        $reply = TicketNote::where('uuid', 'eeeeeeee-0000-4000-8000-000000000001')->sole();
        $this->assertSame(self::TICKET_MESSAGE, $reply->replyTo->uuid);

        $item = ArchiveItem::where('type', 'ticket')->where('original_uuid', self::TICKET)->sole();
        $this->assertSame(
            ['uuid' => self::TICKET_MESSAGE, 'who' => 'יזהר קנייבסקי', 'text' => '@יזהר קנייבסקי שלום, יש לי שאלה (בדיקה)? 👍'],
            $item->payload['chat'][7]['reply_to']
        );
    }

    public function test_it_imports_the_new_chat_fields_of_a_task(): void
    {
        $this->upload('tasks');

        $this->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('data.imported', 1)
            ->assertJsonPath('data.files.0.kind', 'tasks')
            ->assertJsonPath('data.errors', [])
            ->assertJsonPath('data.tickets', []);

        $task = Task::where('uuid', self::TASK)->sole();
        $this->assertSame(6, $task->notes()->withTrashed()->count());
        $this->assertSame(5, $task->notes()->count(), 'a message deleted for everyone is kept soft deleted');

        $deleted = TaskNote::withTrashed()->where('uuid', self::DELETED_MESSAGE)->sole();
        $this->assertTrue($deleted->trashed());
        $this->assertSame('753215157', $deleted->deleter->personal_id);

        $message = TaskNote::where('uuid', self::TASK_MESSAGE)->sole();
        $this->assertSame(2, $message->reactions()->count());
        $this->assertSame(1, $message->mentions()->count());

        $this->assertSame(FileTypeEnum::TASK_NOTE_FILE->value, File::where('uuid', self::PDF)->sole()->type);
        $this->assertNull(File::where('uuid', self::PDF)->sole()->duration);
        $this->assertSame(12, File::where('uuid', self::VOICE)->sole()->duration);
    }

    public function test_the_task_archive_shows_the_deleted_message_the_cancelled_request_and_the_user_lists_of_the_history(): void
    {
        $this->upload('tasks');
        $this->getJson(self::URL)->assertOk();

        $payload = ArchiveItem::where('type', 'task')->where('original_uuid', self::TASK)->sole()->payload;

        $this->assertCount(6, $payload['chat']);
        $this->assertSame('@ניתאי אופנהיים הודעה עם (סוגריים) ושאלה? 👍', $payload['chat'][1]['text']);
        $this->assertSame(['❤️', '✅'], array_column($payload['chat'][1]['reactions'], 'emoji'));

        $deleted = collect($payload['chat'])->firstWhere('uuid', self::DELETED_MESSAGE);
        $this->assertNotNull($deleted['deleted_at']);
        $this->assertSame('ניתאי אופנהיים', $deleted['deleted_by']);

        $this->assertSame('בוטלה', $payload['due_date_requests'][0]['status']);

        $finished = collect($payload['history'])->firstWhere('what', 'מבצעים שסיימו');
        $this->assertSame('מבצעים שסיימו: — ← שירלי לוברבוים', $finished['detail'], 'the users of a history list arrive as objects');
        $this->assertContains('מבצעים שסיימו, הערה', array_column($payload['history'], 'what'));
    }

    public function test_the_files_of_a_ticket_are_linked_like_the_files_of_a_task(): void
    {
        $disk = Storage::disk('minio');
        $disk->buildTemporaryUrlsUsing(fn ($path) => "https://minio.test/{$path}?signed");
        $this->upload('tickets');

        $this->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('data.files.0.attachments', ['stored' => 0, 'missing' => ['voice.m4a']]);

        $disk->put('import-files/' . self::VOICE . '.m4a', 'voice-bytes');
        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.linked', 1);

        $stored = 'loaded-files/' . self::VOICE . '.m4a';
        $this->assertSame('voice-bytes', $disk->get($stored));
        $this->assertSame([], $this->filesIn('import-files'));
        $this->assertSame($stored, File::where('uuid', self::VOICE)->sole()->path);
        $this->assertSame(1, File::count());

        $this->actAsAdmin();
        $item = collect($this->getJson('/api/archive?type=ticket')->assertOk()->json('data'))->firstWhere('original_uuid', self::TICKET);

        $this->assertSame([
            'name' => 'voice.m4a',
            'url' => "https://minio.test/{$stored}?signed",
            'is_image' => false,
            'is_voice' => true,
            'mime_type' => 'audio/mp4',
            'duration' => 12,
            'size' => null,
            'imported' => true,
        ], $item['payload']['chat'][6]['attachments'][0]);
    }

    public function test_the_file_of_a_deleted_message_is_linked_too(): void
    {
        $export = json_decode($this->fixture('tasks'), true);
        $notes = &$export['tasks'][0]['notes'];
        $index = array_search(self::DELETED_MESSAGE, array_column($notes, 'uuid'), true);
        $notes[$index]['files'] = [['uuid' => 'ffffffff-0000-4000-8000-000000000009', 'name' => 'תמונה.png', 'mime_type' => 'image/png', 'duration' => null]];
        Storage::disk('minio')->put('import-jsons/tasks.json', json_encode($export, JSON_UNESCAPED_UNICODE));
        $this->getJson(self::URL)->assertOk();

        Storage::disk('minio')->put('import-files/ffffffff-0000-4000-8000-000000000009.png', 'png-bytes');
        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.linked', 1);

        $this->assertSame('loaded-files/ffffffff-0000-4000-8000-000000000009.png', File::where('uuid', 'ffffffff-0000-4000-8000-000000000009')->sole()->path);
    }

    public function test_a_tickets_json_and_its_files_arrive_from_ftp_under_the_same_names_as_the_tasks(): void
    {
        $ftp = Storage::disk('digital-hatch');
        $ftp->put('outbox/PrtlHatal_0a0a0a0a-0000-4000-8000-000000000001_2026-11-19_13_40_00.json', $this->fixture('tickets'));
        $ftp->put('outbox/PrtlHatalFiles_' . self::VOICE . '_2026-11-19_13_40_05.m4a', 'voice-bytes');
        $this->actAsAdmin();

        $this->postJson('/api/archive/ftp')
            ->assertOk()
            ->assertJsonPath('data.ftp.staged', 2)
            ->assertJsonPath('data.import.imported', 2)
            ->assertJsonPath('data.import.files.0.kind', 'tickets');

        $this->assertSame(2, Ticket::count());
        $this->assertSame('loaded-files/PrtlHatalFiles_' . self::VOICE . '_2026-11-19_13_40_05.m4a', File::where('uuid', self::VOICE)->sole()->path);
        $this->assertSame([], $ftp->files('outbox'));
    }

    public function test_a_voice_recording_in_any_format_the_app_accepts_is_read_from_ftp(): void
    {
        $ftp = Storage::disk('digital-hatch');
        $ftp->put('outbox/PrtlHatalFiles_' . self::VOICE . '_2026-11-19_13_40_05.webm', 'voice-bytes');
        $this->actAsAdmin();

        $this->postJson('/api/archive/ftp')->assertOk()->assertJsonPath('data.ftp.staged', 1)->assertJsonPath('data.ftp.skipped', []);
    }

    public function test_archive_import_accepts_the_tickets_export_as_an_upload(): void
    {
        $this->actAsAdmin();
        $export = UploadedFile::fake()->createWithContent('tickets_2026-11-19_13-31-54.json', $this->fixture('tickets'));

        $this->post('/api/archive/import', ['file' => $export], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.imported', 2);

        $this->assertSame(2, ArchiveItem::where('type', 'ticket')->count());
    }

    public function test_an_invalid_ticket_is_reported_and_the_others_are_still_imported(): void
    {
        $export = json_decode($this->fixture('tickets'), true);
        $export['tickets'][0]['status'] = 'unknown';
        Storage::disk('minio')->put('import-jsons/tickets.json', json_encode($export, JSON_UNESCAPED_UNICODE));

        $this->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('data.imported', 1)
            ->assertJsonPath('data.errors.0.row', self::TICKET);

        $this->assertSame(1, Ticket::count());
        $this->assertCount(1, $this->filesIn('import-jsons'), 'the file waits for a fixed export');
    }

    public function test_the_dates_of_the_export_are_read_in_the_configured_time_zone(): void
    {
        config(['archive.export_timezone' => 'Asia/Jerusalem']);
        $this->upload('tickets');
        $this->getJson(self::URL)->assertOk();

        $this->assertSame('2026-11-19 11:31:48', Ticket::where('uuid', self::TICKET)->sole()->closed_at->utc()->toDateTimeString());
    }
}
