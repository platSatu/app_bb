<?php

use App\Models\Invoice;
use App\Models\ScheduleAttendance;
use App\Models\ScheduleGrade;
use App\Models\ScheduleProgress;
use App\Models\ScheduleSession;
use App\Models\ScheduleStudent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * API aplikasi Android murid (/api/v1/murid): login token, data hanya milik akun sendiri, dan hanya membaca.
 * Data uji memakai helper chatbot Jadwal (ScheduleBotHelpers.php): branch + Natan + satu les besok 10.30–11.00.
 */
require_once __DIR__.'/../../Schedule/ScheduleBotHelpers.php';

/** Natan terhubung ke akun orang tua; murid lain (branch lain, akun lain) untuk uji batas data. */
function amaSetup(): array
{
    $s = swbSetup();
    $parent = User::factory()->create(['email' => 'mom.natan@mail.test']);
    ScheduleStudent::whereKey($s['attendance']->student_id)->update(['user_id' => $parent->id]);

    return [...$s, 'parent' => $parent, 'student' => ScheduleStudent::findOrFail($s['attendance']->student_id), 'other' => amaOther()];
}

/** Murid lain di branch lain, milik akun lain, dengan satu les besok. */
function amaOther(): array
{
    $branch = swbBranch(['schedules']);
    $master = swbMaster($branch);
    $student = (string) Str::uuid();
    DB::table('schedule_students')->insert(['id' => $student, 'branch_id' => $branch->id, 'name' => 'Murid Lain', 'user_id' => User::factory()->create()->id,
        'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

    $start = today()->addDay()->setTime(13, 0);
    $session = tap((new ScheduleSession())->forceFill([...$master, 'branch_id' => $branch->id, 'date' => $start->toDateString(), 'start_at' => $start,
        'end_at' => $start->copy()->addMinutes(30), 'status' => ScheduleSession::STATUS_SCHEDULED]))->save();
    (new ScheduleAttendance())->forceFill(['session_id' => $session->id, 'student_id' => $student, 'status' => ScheduleAttendance::STATUS_PENDING])->save();

    return ['branch' => $branch->refresh(), 'student_id' => $student];
}

function amaToken(User $user): string
{
    return $user->createToken('murid:test', ['murid'], now()->addDays(90))->plainTextToken;
}

function amaInvoice(array $s, string $studentId, string $status = Invoice::STATUS_UNPAID): Invoice
{
    return tap((new Invoice())->forceFill([
        'branch_id' => $s['branch']->id, 'company_id' => $s['branch']->company_id, 'source' => Invoice::SOURCE_SCHEDULE,
        'number' => 'INV-'.Str::upper(Str::random(8)), 'token' => Str::random(48), 'external_id' => 'jadwal:'.$studentId.':grade:'.today()->format('Y-m'),
        'description' => 'SPP Desember · Natan', 'customer_name' => 'Mom Natan', 'amount' => 400000, 'due_date' => today()->addDays(7), 'status' => $status,
    ]))->save();
}

it('login berhasil memberi token khusus murid berlaku 90 hari beserta daftar anak', function () {
    $s = amaSetup();

    $response = $this->postJson('/api/v1/murid/login', ['email' => 'mom.natan@mail.test', 'password' => 'password', 'device' => 'Pixel 8'])
        ->assertOk()->assertJsonPath('success', true)
        ->assertJsonPath('data.students.0.name', 'Natan')
        ->assertJsonCount(1, 'data.students');

    $token = $s['parent']->tokens()->sole();
    expect($token->abilities)->toBe(['murid'])
        ->and($token->name)->toBe('murid:Pixel 8')
        ->and($token->expires_at->isSameDay(now()->addDays(90)))->toBeTrue();

    $this->withToken($response->json('data.token'))->getJson('/api/v1/murid/saya')->assertOk()->assertJsonPath('data.user.email', 'mom.natan@mail.test');
});

it('login salah dibatasi seperti web, akun tanpa murid dan akun nonaktif ditolak dengan pesan jelas', function () {
    amaSetup();

    foreach (range(1, 5) as $i) {
        $this->postJson('/api/v1/murid/login', ['email' => 'mom.natan@mail.test', 'password' => 'salah'])->assertStatus(422)->assertJsonPath('success', false);
    }
    $this->postJson('/api/v1/murid/login', ['email' => 'mom.natan@mail.test', 'password' => 'password'])->assertStatus(429);

    $owner = User::factory()->create(['email' => 'owner.lain@mail.test']);
    $this->postJson('/api/v1/murid/login', ['email' => 'owner.lain@mail.test', 'password' => 'password'])
        ->assertStatus(403)->assertJsonPath('message', fn ($m) => str_contains($m, 'belum terhubung ke data murid'));

    $owner->forceFill(['status' => 'inactive'])->save();
    $this->postJson('/api/v1/murid/login', ['email' => 'owner.lain@mail.test', 'password' => 'password'])->assertStatus(403)->assertJsonPath('message', User::INACTIVE_MESSAGE);

    expect(DB::table('personal_access_tokens')->count())->toBe(0);
});

it('tanpa token, token kemampuan lain, atau akses portal dimatikan: data tidak bisa dibuka', function () {
    $s = amaSetup();

    $this->getJson('/api/v1/murid/beranda')->assertUnauthorized();
    $this->withToken($s['parent']->createToken('lain', ['lain'])->plainTextToken)->getJson('/api/v1/murid/beranda')->assertUnauthorized();

    // Guard Sanctum mengingat user dari request sebelumnya di dalam satu tes; dilupakan supaya token baru yang dipakai.
    $this->app['auth']->forgetGuards();
    $token = amaToken($s['parent']);
    ScheduleStudent::whereKey($s['student']->id)->update(['user_id' => null]);
    $this->withToken($token)->getJson('/api/v1/murid/beranda')->assertForbidden()->assertJsonPath('success', false);
});

it('jadwal hanya berisi les milik anak sendiri; id murid lain dijawab 404', function () {
    $s = amaSetup();
    $token = amaToken($s['parent']);

    $this->withToken($token)->getJson('/api/v1/murid/jadwal')->assertOk()
        ->assertJsonCount(1, 'data.items')
        ->assertJsonPath('data.items.0.teacher', 'Bu Sari')
        ->assertJsonPath('data.items.0.room', 'Studio A')
        ->assertJsonPath('data.items.0.students.0.name', 'Natan')
        ->assertJsonPath('data.meta.total', 1);

    $this->withToken($token)->getJson('/api/v1/murid/jadwal?anak='.$s['other']['student_id'])->assertNotFound();
});

it('kehadiran dan beranda: les selesai terhitung, rekor hadir dihitung dari yang terbaru', function () {
    $s = amaSetup();
    $s['session']->forceFill(['status' => ScheduleSession::STATUS_DONE])->save();
    $s['attendance']->forceFill(['status' => ScheduleAttendance::STATUS_PRESENT])->save();
    $token = amaToken($s['parent']);

    $this->withToken($token)->getJson('/api/v1/murid/kehadiran')->assertOk()
        ->assertJsonPath('data.items.0.status', ScheduleAttendance::STATUS_PRESENT)
        ->assertJsonPath('data.summary.present', 1)
        ->assertJsonPath('data.summary.absent', 0);

    $this->withToken($token)->getJson('/api/v1/murid/kehadiran?bulan=2026-13')->assertStatus(422);

    $this->withToken($token)->getJson('/api/v1/murid/beranda')->assertOk()
        ->assertJsonPath('data.next_session', null)
        ->assertJsonPath('data.streaks.0.present', 1);
});

it('raport hanya Grade yang progresnya ditampilkan ke orang tua, lengkap dengan persen untuk grafik', function () {
    $s = amaSetup();
    $grade = ScheduleGrade::findOrFail($s['session']->grade_id);
    $grade->forceFill(['progress' => ['enabled' => true, 'parent' => true, 'scale' => 'level',
        'aspects' => [['key' => 'a1', 'name' => 'Teknik']], 'levels' => ['Belum', 'Sedang', 'Sudah', 'Baik']]])->save();
    (new ScheduleProgress())->forceFill(['branch_id' => $s['branch']->id, 'student_id' => $s['student']->id, 'grade_id' => $grade->id,
        'period' => today()->startOfMonth(), 'scores' => ['a1' => 3], 'summary' => 'Makin lancar'])->save();
    $token = amaToken($s['parent']);

    $this->withToken($token)->getJson('/api/v1/murid/raport')->assertOk()
        ->assertJsonPath('data.groups.0.aspects.0.name', 'Teknik')
        ->assertJsonPath('data.groups.0.reports.0.scores.0.label', '3 · Sudah')
        ->assertJsonPath('data.groups.0.reports.0.scores.0.percent', 75)
        ->assertJsonPath('data.groups.0.reports.0.summary', 'Makin lancar');

    $grade->forceFill(['progress' => [...$grade->progress, 'parent' => false]])->save();
    $this->withToken($token)->getJson('/api/v1/murid/raport')->assertOk()->assertJsonCount(0, 'data.groups');
});

it('tagihan: hanya tagihan les milik anak sendiri, belum lunas di atas dengan link bayar', function () {
    $s = amaSetup();
    amaInvoice($s, $s['student']->id, Invoice::STATUS_PAID);
    $unpaid = amaInvoice($s, $s['student']->id);
    amaInvoice($s, $s['student']->id, Invoice::STATUS_CANCELLED);
    amaInvoice($s['other'], $s['other']['student_id']);
    $token = amaToken($s['parent']);

    $this->withToken($token)->getJson('/api/v1/murid/tagihan')->assertOk()
        ->assertJsonCount(2, 'data.items')
        ->assertJsonPath('data.items.0.number', $unpaid->number)
        ->assertJsonPath('data.items.0.pay_url', $unpaid->payUrl())
        ->assertJsonPath('data.items.0.student.name', 'Natan')
        ->assertJsonPath('data.items.1.pay_url', null);

    $this->withToken($token)->getJson('/api/v1/murid/beranda')->assertOk()
        ->assertJsonPath('data.unpaid.count', 1)
        ->assertJsonPath('data.unpaid.total', 400000);
});

it('kartu berisi kode QR yang sama dengan kartu web; logout menghapus token', function () {
    $s = amaSetup();
    $token = amaToken($s['parent']);

    $qr = $this->withToken($token)->getJson('/api/v1/murid/kartu')->assertOk()->json('data.cards.0.qr');
    expect(ScheduleStudent::idFromQr($qr))->toBe($s['student']->id);

    $this->withToken($token)->postJson('/api/v1/murid/logout')->assertOk();
    expect($s['parent']->tokens()->count())->toBe(0);
});

it('API murid hanya membaca: data jadwal, absensi, dan tagihan tidak berubah', function () {
    $s = amaSetup();
    $invoice = amaInvoice($s, $s['student']->id);
    $token = amaToken($s['parent']);
    $before = [$s['session']->refresh()->toArray(), $s['attendance']->refresh()->toArray(), $invoice->refresh()->toArray()];

    foreach (['saya', 'beranda', 'jadwal', 'kehadiran', 'raport', 'tagihan', 'kartu'] as $path) {
        $this->withToken($token)->getJson('/api/v1/murid/'.$path)->assertOk();
    }

    expect([$s['session']->refresh()->toArray(), $s['attendance']->refresh()->toArray(), $invoice->refresh()->toArray()])->toBe($before);
});
