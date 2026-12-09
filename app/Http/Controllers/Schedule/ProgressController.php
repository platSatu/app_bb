<?php

namespace App\Http\Controllers\Schedule;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Schedule\Concerns\InScheduleArea;
use App\Models\ScheduleProgress;
use App\Models\ScheduleStudent;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Admin: riwayat progres satu murid (semua Bidang, 12 bulan terakhir). Murid dicari lewat accessibleBy(). */
class ProgressController extends Controller
{
    use InScheduleArea;

    public function show(Request $request, string $student): View
    {
        $item = ScheduleStudent::accessibleBy($request->user())->with('branch:id,name')->findOrFail($student);

        return view('schedule.students.progress', [
            'student' => $item,
            'groups' => ScheduleProgress::history([$item->getKey()]),
            'routes' => $this->routes($request),
            'resource' => 'students',
            'isAdmin' => $this->isAdmin($request),
        ]);
    }
}
