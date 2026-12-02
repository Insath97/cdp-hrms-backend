<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\CreateAttendanceRequest;
use App\Http\Requests\UpdateAttendanceRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Auth;
use Carbon\Carbon;
use App\Models\Attendance;
use App\Models\AttendanceUpdateRequest;
use App\Models\Employee;
use App\Models\User;
use App\Models\Geofence;
use App\Models\OpenLocationMember;
use App\Models\Leave;
use App\Models\Holiday;
use App\Http\Controllers\V1\GeofenceController;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use App\Traits\ActivityLogTrait;

class AttendanceController extends Controller implements HasMiddleware
{
    use ActivityLogTrait;
    public static function middleware(): array
    {
        return [
            new Middleware('permission:Attendance Index|Attendance View Team', only: ['index']),
            new Middleware('permission:Attendance Index', only: ['show']),
            new Middleware('permission:Attendance Create', only: ['store']),
            new Middleware('permission:Attendance Update', only: ['update', 'clockOut']),
            new Middleware('permission:Attendance Delete', only: ['destroy', 'forceDelete', 'restore']),
            new Middleware('permission:Attendance Report|Attendance View Team', only: ['dailyReport', 'weeklyReport', 'monthlyReport']),
        ];
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        try {
            $perPage = $request->get('per_page', 15);
            $query = Attendance::query();

            if ($request->boolean('only_trashed')) {
                $query->onlyTrashed();
            } elseif ($request->boolean('with_trashed')) {
                $query->withTrashed();
            }

            if ($request->has('search')) {
                $query->search($request->search);
            }

            if ($request->has('employee_id')) {
                $query->byEmployee($request->employee_id);
            }

            if ($request->filled('employee_ids')) {
                $employeeIds = $this->parseIdList($request->input('employee_ids'));
                if (empty($employeeIds)) {
                    $query->whereRaw('1 = 0');
                } else {
                    $query->whereIn('employee_id', $employeeIds);
                }
            }

            if ($request->filled('user_id')) {
                $query->where('user_id', $request->input('user_id'));
            }

            if ($request->filled('manager_id')) {
                $query->whereIn('employee_id', $this->teamEmployeeIds($request->input('manager_id')));
            }

            if ($request->filled('branch_id')) {
                $branchId = $request->input('branch_id');
                $query->where(function ($branchQuery) use ($branchId) {
                    $branchQuery->whereHas('employee', function ($employeeQuery) use ($branchId) {
                        $employeeQuery->where('branch_id', $branchId);
                    })->orWhereHas('user.employee', function ($employeeQuery) use ($branchId) {
                        $employeeQuery->where('branch_id', $branchId);
                    });
                });
            }

            if ($request->filled('department_id')) {
                $departmentId = $request->input('department_id');
                $query->where(function ($departmentQuery) use ($departmentId) {
                    $departmentQuery->whereHas('employee', function ($employeeQuery) use ($departmentId) {
                        $employeeQuery->where('department_id', $departmentId);
                    })->orWhereHas('user.employee', function ($employeeQuery) use ($departmentId) {
                        $employeeQuery->where('department_id', $departmentId);
                    });
                });
            }

            if ($request->has('date')) {
                $query->byDate($request->date);
            }

            if ($request->has('from_date') && $request->has('to_date')) {
                $query->dateRange($request->from_date, $request->to_date);
            }

            // Users with only the team permission must never see company-wide data.
            $this->applyTeamScope($query);

            $attendances = $query->with(['employee.branch', 'user.employee.branch'])->paginate($perPage);

            Log::info('Attendances index accessed', [
                'user_id' => Auth::id(),
                'filters' => $request->only(['search', 'employee_id', 'date', 'from_date', 'to_date', 'per_page']),
                'count' => $attendances->count()
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'Attendances retrieved successfully',
                'data' => $attendances
            ], 200);
        } catch (\Throwable $th) {
            Log::error('Failed to retrieve attendances', [
                'user_id' => Auth::id(),
                'error' => $th->getMessage()
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve attendances',
                'error' => $th->getMessage()
            ], 500);
        }
    }

    /**
     * Store a newly created resource in storage (Clock In)
     */
    public function store(CreateAttendanceRequest $request)
    {
        try {
            $data = $request->validated();
            $authUser = Auth::user();

            $targetUserId = $data['user_id'] ?? $authUser->id;
            $targetUser = ($targetUserId == $authUser->id) ? $authUser : User::with('employee')->find($targetUserId);
            $employee = $targetUser?->employee;

            if ($employee && !isset($data['employee_id'])) {
                $data['employee_id'] = $employee->id;
            }

            // Capture IP addresses
            if (!isset($data['in_ipAddress'])) {
                $data['in_ipAddress'] = $request->ip();
            }
            if (isset($data['clock_out']) && !isset($data['out_ipAddress'])) {
                $data['out_ipAddress'] = $request->ip();
            }

            Log::info('Store method executed', ['data' => $data]);

            $date = $data['date'] ?? now()->toDateString();
            $dateStr = ($date instanceof Carbon) ? $date->toDateString() : Carbon::parse($date)->toDateString();
            $data['date'] = $dateStr;

            // Check if attendance already exists for this user and date
            $existingAttendance = Attendance::where('user_id', $targetUserId)
                ->whereDate('date', $dateStr)
                ->first();

            // Determine if this is a real-time clock-in or an attendance correction/manual entry
            $isToday = Carbon::parse($dateStr)->isToday();
            $isClockInOnly = isset($data['clock_in']) && (!isset($data['clock_out']) || empty($data['clock_out']));
            $isSelf = ($targetUserId == $authUser->id);
            $hasReason = $request->filled('reason');

            // A real-time clock-in is for today, by self, clock_in only, without correction reason, and not already clocked in
            $isRealTimeClockIn = $isToday && $isClockInOnly && $isSelf && !$hasReason && (!$existingAttendance || !$existingAttendance->clock_in);

            // Corrections to the employee's own attendance must always await
            // approval - even when the employee has no reporting manager (those
            // are approved by an administrator). Other updates keep the
            // existing manager-approval routing.
            $isSelfCorrection = $hasReason && $isSelf;

            // If not a Super Admin, and the update needs approval, route it to
            // an AttendanceUpdateRequest.
            if (!$authUser->hasRole('Super Admin') && $employee && !$isRealTimeClockIn && ($isSelfCorrection || $employee->reporting_manager_id)) {
                if (!$existingAttendance) {
                    $attendance = Attendance::create([
                        'user_id'       => $targetUserId,
                        'employee_id'   => $employee->id,
                        'date'          => $dateStr,
                        'clock_in'      => null,
                        'clock_out'     => null,
                        'working_hours' => 0,
                        'status'        => 'absent',
                        'in_ipAddress'  => $data['in_ipAddress'] ?? $request->ip(),
                    ]);
                } else {
                    $attendance = $existingAttendance;
                }

                return $this->submitAttendanceUpdateRequest($attendance, $employee, $authUser, $data, $request);
            }

            // `reason` is not an attendance column; it is only used by the
            // approval workflow above.
            unset($data['reason']);

            // Geofence / allowed-location check only for real-time clock-in
            if ($isRealTimeClockIn) {
                $latitude = $request->input('latitude');
                $longitude = $request->input('longitude');

                $userForCheck = $targetUser ?? $authUser;

                $hasOpenLocation = (bool) $userForCheck?->hasOpenLocationAccess();
                $allowedLocations = $userForCheck
                    ? $userForCheck->allowedLocations()->where('is_active', true)->with('geofence')->get()
                        ->filter(fn ($loc) => $loc->geofence && $loc->geofence->is_active)
                        ->values()
                    : collect();
                $hasAllowedLocations = $allowedLocations->isNotEmpty();

                $matchedGeofenceName = null;

                // 1. First check whether user is within an allowed location
                if ($hasAllowedLocations && $latitude !== null && $longitude !== null) {
                    foreach ($allowedLocations as $loc) {
                        $gf = $loc->geofence;
                        if (!$gf || !$gf->is_active) continue;
                        $dist = GeofenceController::haversineDistance(
                            (float) $latitude,
                            (float) $longitude,
                            (float) $gf->latitude,
                            (float) $gf->longitude
                        );
                        if ($dist <= (float) $gf->radius_meters) {
                            $matchedGeofenceName = $gf->name;
                            $data['in_latitude'] = $latitude;
                            $data['in_longitude'] = $longitude;
                            $data['in_geofence_name'] = $gf->name;
                            break;
                        }
                    }
                }

                // 2. If not inside allowed locations, check for open location access
                if (!$matchedGeofenceName) {
                    if ($hasOpenLocation) {
                        if ($latitude !== null && $longitude !== null) {
                            $data['in_latitude'] = $latitude;
                            $data['in_longitude'] = $longitude;
                        }
                        $data['in_geofence_name'] = OpenLocationMember::LABEL;
                    } else {
                        // 3. No allowed location match and no open location access
                        return response()->json([
                            'status' => 'error',
                            'message' => $hasAllowedLocations ? 'you are not in allowed area' : 'contact admin',
                        ], 403);
                    }
                }
            }

            // Ensure clock_in is stored as full datetime
            if (isset($data['clock_in'])) {
                $clockInTime = $data['clock_in'];
                if (strlen($clockInTime) <= 8 && strpos($clockInTime, ':') !== false) {
                    $data['clock_in'] = Carbon::parse($dateStr . ' ' . $clockInTime);
                } else {
                    $data['clock_in'] = Carbon::parse($clockInTime);
                }
            }

            $gracePeriod = \App\Models\AttendanceSetting::getIntSetting('grace_period_minutes', 5);
            $officeStartStr = \App\Models\AttendanceSetting::getSetting('office_start_time', '09:00:00');
            $data['grace_period_applied'] = $gracePeriod;

            if (isset($data['clock_in'])) {
                if (\App\Models\Holiday::isHoliday($dateStr)) {
                    $data['late_minutes'] = 0;
                    $data['exceeds_grace_period'] = 0;
                } else {
                    $officeStartDateTime = Carbon::parse($dateStr . ' ' . $officeStartStr);
                    if ($data['clock_in'] > $officeStartDateTime) {
                        $lateMinutes = (int) $officeStartDateTime->diffInMinutes($data['clock_in']);
                        $data['late_minutes'] = $lateMinutes;
                        $data['exceeds_grace_period'] = ($lateMinutes > $gracePeriod) ? 1 : 0;
                    } else {
                        $data['late_minutes'] = 0;
                        $data['exceeds_grace_period'] = 0;
                    }
                }
            }

            // Calculate working hours if both clock_in and clock_out are provided
            if (isset($data['clock_out']) && $data['clock_out']) {
                $clockOutTime = $data['clock_out'];
                if (strlen($clockOutTime) <= 8 && strpos($clockOutTime, ':') !== false) {
                    $data['clock_out'] = Carbon::parse($dateStr . ' ' . $clockOutTime);
                } else {
                    $data['clock_out'] = Carbon::parse($clockOutTime);
                }

                $data['working_hours'] = Attendance::calculateWorkingHours($data['clock_in'], $data['clock_out']);
                $data['status'] = 'present';
            } elseif (isset($data['clock_in'])) {
                $data['status'] = 'present';
            }

            if ($existingAttendance) {
                $existingAttendance->update($data);
                $attendance = $existingAttendance;
                $action = 'UPDATE';
                $message = 'Attendance updated successfully';
                $statusCode = 200;
            } else {
                $attendance = Attendance::create($data);
                $action = 'CREATE';
                $message = 'Attendance created successfully';
                $statusCode = 201;
            }

            $this->logActivity($action, 'Attendance', "{$action} attendance record on {$attendance->date} for Employee ID: {$attendance->employee_id}", $data);

            // Trigger rule processing automatically
            $this->executeProcessRules($dateStr, $attendance->employee_id);

            Log::info("Attendance {$action}d", [
                'user_id' => $authUser->id,
                'attendance_id' => $attendance->id,
                'employee_id' => $attendance->employee_id,
                'target_user_id' => $attendance->user_id,
                'date' => $attendance->date,
                'clock_in' => $attendance->clock_in,
                'clock_out' => $attendance->clock_out,
                'working_hours' => $attendance->working_hours,
                'status' => $attendance->status,
            ]);

            return response()->json([
                'status' => 'success',
                'message' => $message,
                'data' => $attendance->load('employee', 'user')
            ], $statusCode);
        } catch (\Throwable $th) {
            Log::error('Failed to create attendance', [
                'user_id' => Auth::id(),
                'error' => $th->getMessage(),
                'trace' => $th->getTraceAsString()
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to create attendance',
                'error' => $th->getMessage()
            ], 500);
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        try {
            $attendance = Attendance::with('employee', 'user')->find($id);

            if (!$attendance) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Attendance not found'
                ], 404);
            }

            Log::info('Attendance viewed', [
                'user_id' => Auth::id(),
                'attendance_id' => $attendance->id
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'Attendance retrieved successfully',
                'data' => $attendance->load('employee', 'user')
            ], 200);
        } catch (\Throwable $th) {
            Log::error('Failed to retrieve attendance', [
                'user_id' => Auth::id(),
                'error' => $th->getMessage()
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve attendance',
                'error' => $th->getMessage()
            ], 500);
        }
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdateAttendanceRequest $request, ?string $id = null)
    {
        try {
            $data = $request->validated();
            $user = Auth::user();

            $attendanceId = $id ?? $request->input('id') ?? $request->input('attendance_id');
            $attendance = $attendanceId ? Attendance::find($attendanceId) : null;

            $targetUserId = $data['user_id'] ?? ($attendance ? $attendance->user_id : $user->id);
            $targetUser = ($targetUserId == $user->id) ? $user : User::with('employee')->find($targetUserId);
            $employee = $targetUser?->employee ?? $user->employee;

            if (!$attendance && $request->filled('date')) {
                $dateStr = Carbon::parse($request->input('date'))->toDateString();
                $attendance = Attendance::where('user_id', $targetUserId)
                    ->whereDate('date', $dateStr)
                    ->first();

                if (!$attendance && $employee) {
                    $attendance = Attendance::create([
                        'user_id'       => $targetUserId,
                        'employee_id'   => $employee->id,
                        'date'          => $dateStr,
                        'clock_in'      => null,
                        'clock_out'     => null,
                        'working_hours' => 0,
                        'status'        => 'absent',
                    ]);
                }
            }

            if (!$attendance) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Attendance not found'
                ], 404);
            }

            // Corrections to the employee's own attendance must always await
            // approval - even when the employee has no reporting manager (those
            // are approved by an administrator). Other updates keep the
            // existing manager-approval routing.
            $isSelfCorrection = $attendance->user_id == $user->id && $request->filled('reason');

            if (!$user->hasRole('Super Admin') && $employee && ($isSelfCorrection || $employee->reporting_manager_id)) {
                return $this->submitAttendanceUpdateRequest($attendance, $employee, $user, $data, $request);
            }

            // Determine if user_id update is requested and whether it's safe
            $allowUserIdUpdate = false;
            $requestedUserId = $data['user_id'] ?? null;
            if ($requestedUserId) {
                if ($attendance->user_id === null || $attendance->user_id == $requestedUserId) {
                    $allowUserIdUpdate = true;
                } else {
                    // Check for conflict: another attendance for same user and date
                    $conflict = Attendance::where('user_id', $requestedUserId)
                        ->where('date', $attendance->date)
                        ->where('id', '<>', $attendance->id)
                        ->exists();

                    if ($conflict) {
                        return response()->json([
                            'status' => 'error',
                            'message' => 'Another attendance exists for this user on the same date'
                        ], 409);
                    }

                    $allowUserIdUpdate = true;
                }
            }

            // Handle datetime conversion for clock_in and clock_out if provided
            if (isset($data['clock_in']) && $data['clock_in']) {
                $clockInTime = $data['clock_in'];
                $date = $attendance->date instanceof Carbon ? $attendance->date->toDateString() : $attendance->date;

                if (strlen($clockInTime) <= 8 && strpos($clockInTime, ':') !== false) {
                    $data['clock_in'] = Carbon::parse($date . ' ' . $clockInTime);
                } else {
                    $data['clock_in'] = Carbon::parse($clockInTime);
                }
            }

            if (!isset($data['employee_id']) && isset($data['user_id'])) {
                // Determine employee_id if changing users
                $user = User::with('employee')->find($data['user_id']);
                if ($user && $user->employee) {
                    $data['employee_id'] = $user->employee->id;
                }
            }

            $gracePeriod = \App\Models\AttendanceSetting::getIntSetting('grace_period_minutes', 5);
            $officeStartStr = \App\Models\AttendanceSetting::getSetting('office_start_time', '09:00:00');
            $data['grace_period_applied'] = $gracePeriod;

            $testClockInRaw = $data['clock_in'] ?? $attendance->clock_in;
            $testClockIn = $testClockInRaw ? Carbon::parse($testClockInRaw) : null;
            if ($testClockIn) {
                $dateToUse = $data['date'] ?? ($attendance->date instanceof Carbon ? $attendance->date->toDateString() : $attendance->date);
                $officeStartDateTime = Carbon::parse($dateToUse . ' ' . $officeStartStr);
                
                if ($testClockIn > $officeStartDateTime) {
                    $lateMinutes = (int) $officeStartDateTime->diffInMinutes($testClockIn);
                    $data['late_minutes'] = $lateMinutes;
                    $data['exceeds_grace_period'] = ($lateMinutes > $gracePeriod) ? 1 : 0;
                } else {
                    $data['late_minutes'] = 0;
                    $data['exceeds_grace_period'] = 0;
                }
            }

            // Calculate working hours when clock_out is provided
            if (isset($data['clock_out']) && $data['clock_out']) {
                $clockOutTime = $data['clock_out'];
                $date = $attendance->date instanceof Carbon ? $attendance->date->toDateString() : $attendance->date;

                if (strlen($clockOutTime) <= 8 && strpos($clockOutTime, ':') !== false) {
                    $data['clock_out'] = Carbon::parse($date . ' ' . $clockOutTime);
                } else {
                    $data['clock_out'] = Carbon::parse($clockOutTime);
                }

                $clock_in = $data['clock_in'] ?? $attendance->clock_in;
                $data['working_hours'] = Attendance::calculateWorkingHours($clock_in, $data['clock_out']);
                $data['status'] = 'present';
            }

            // Remove user_id from mass-updated data to handle it explicitly
            if (isset($data['user_id'])) {
                unset($data['user_id']);
            }

            // `reason` is not an attendance column; it is only used by the
            // approval workflow above.
            unset($data['reason']);

            $attendance->update($data);

            $this->logActivity('UPDATE', 'Attendance', "Updated attendance record (ID: {$attendance->id})", $data);

            if ($allowUserIdUpdate && $requestedUserId) {
                $attendance->user_id = $requestedUserId;
                $attendance->save();
            }

            // Trigger rule processing automatically
            $dateStr = ($attendance->date instanceof Carbon) ? $attendance->date->toDateString() : Carbon::parse($attendance->date)->toDateString();
            $this->executeProcessRules($dateStr, $attendance->employee_id);

            Log::info('Attendance updated directly (Admin)', [
                'attendance_id' => $attendance->id,
                'updated_fields' => array_keys($data),
                'working_hours' => $attendance->working_hours,
                'status' => $attendance->status,
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'Attendance updated successfully',
                'data' => $attendance->load('employee', 'user')
            ], 200);
        } catch (\Throwable $th) {
            Log::error('Failed to update attendance', [
                'user_id' => Auth::id(),
                'error' => $th->getMessage()
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to update attendance',
                'error' => $th->getMessage()
            ], 500);
        }
    }

    /**
     * Clock out the current user's active attendance for today.
     */
    public function clockOut(Request $request)
    {
        try {
            $user = Auth::user();

            $attendance = null;
            $recordId = $request->input('id');
            if ($recordId) {
                $attendance = Attendance::where('id', $recordId)
                    ->where('user_id', $user->id)
                    ->whereNull('clock_out')
                    ->first();
            }
            if (!$attendance) {
                $attendance = Attendance::where('user_id', $user->id)
                    ->whereDate('date', now()->toDateString())
                    ->whereNull('clock_out')
                    ->latest()
                    ->first();
            }

            if (!$attendance) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'No active attendance found'
                ], 404);
            }

            // Get the clock out time
            $clockOutInput = $request->input('clock_out', now()->format('H:i:s'));

            // Create a full datetime by combining date and time
            $date = $attendance->date instanceof Carbon ? $attendance->date->toDateString() : $attendance->date;
            $clockOutDateTime = Carbon::parse($date . ' ' . $clockOutInput);

            // Store full datetime
            $attendance->clock_out = $clockOutDateTime;

            // Geofence / allowed-location check for clock-out
            $latitude = $request->input('latitude');
            $longitude = $request->input('longitude');

            $hasOpenLocation = (bool) $user->hasOpenLocationAccess();
            $allowedLocations = $user->allowedLocations()->where('is_active', true)->with('geofence')->get()
                ->filter(fn ($loc) => $loc->geofence && $loc->geofence->is_active)
                ->values();
            $hasAllowedLocations = $allowedLocations->isNotEmpty();

            $matchedGeofenceName = null;

            // 1. First check whether user is within an allowed location
            if ($hasAllowedLocations && $latitude !== null && $longitude !== null) {
                foreach ($allowedLocations as $loc) {
                    $gf = $loc->geofence;
                    if (!$gf || !$gf->is_active) continue;
                    $dist = GeofenceController::haversineDistance(
                        (float) $latitude,
                        (float) $longitude,
                        (float) $gf->latitude,
                        (float) $gf->longitude
                    );
                    if ($dist <= (float) $gf->radius_meters) {
                        $matchedGeofenceName = $gf->name;
                        $attendance->out_latitude = $latitude;
                        $attendance->out_longitude = $longitude;
                        $attendance->out_geofence_name = $gf->name;
                        break;
                    }
                }
            }

            // 2. If not inside allowed locations, check for open location access
            if (!$matchedGeofenceName) {
                if ($hasOpenLocation) {
                    if ($latitude !== null && $longitude !== null) {
                        $attendance->out_latitude = $latitude;
                        $attendance->out_longitude = $longitude;
                    }
                    $attendance->out_geofence_name = OpenLocationMember::LABEL;
                } else {
                    // 3. No allowed location match and no open location access
                    return response()->json([
                        'status' => 'error',
                        'message' => $hasAllowedLocations ? 'you are not in allowed area' : 'contact admin',
                    ], 403);
                }
            }

            // Capture out IP Address
            if (!$attendance->out_ipAddress) {
                $attendance->out_ipAddress = $request->ip();
            }

            if ($attendance->clock_in) {
                $attendance->working_hours = Attendance::calculateWorkingHours($attendance->clock_in, $clockOutInput);
                $attendance->status = 'present';
            }

            $attendance->save();

            $this->logActivity('CLOCK_OUT', 'Attendance', "Clocked out attendance record (ID: {$attendance->id})");

            Log::info('Attendance clocked out', [
                'user_id' => Auth::id(),
                'attendance_id' => $attendance->id,
                'clock_out' => $attendance->clock_out,
                'working_hours' => $attendance->working_hours,
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'Clocked out successfully',
                'data' => $attendance->load('employee', 'user')
            ], 200);
        } catch (\Throwable $th) {
            Log::error('Failed to clock out attendance', [
                'user_id' => Auth::id(),
                'error' => $th->getMessage(),
                'trace' => $th->getTraceAsString()
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to clock out attendance',
                'error' => $th->getMessage()
            ], 500);
        }
    }

    /**
     * Remove the specified resource from storage (Soft Delete).
     */
    public function destroy(string $id)
    {
        try {
            $attendance = Attendance::find($id);

            if (!$attendance) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Attendance not found'
                ], 404);
            }

            $attendance->delete();

            $this->logActivity('DELETE', 'Attendance', "Soft deleted attendance record (ID: {$attendance->id})");

            Log::info('Attendance soft deleted', [
                'user_id' => Auth::id(),
                'attendance_id' => $id,
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'Attendance deleted successfully',
            ], 200);
        } catch (\Throwable $th) {
            Log::error('Failed to delete attendance', [
                'user_id' => Auth::id(),
                'error' => $th->getMessage()
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to delete attendance',
                'error' => $th->getMessage()
            ], 500);
        }
    }

    /**
     * Permanently remove the specified attendance resource from storage.
     */
    public function forceDelete(string $id)
    {
        try {
            $attendance = Attendance::withTrashed()->find($id);

            if (!$attendance) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Attendance not found'
                ], 404);
            }

            $attendance->forceDelete();

            $this->logActivity('FORCE_DELETE', 'Attendance', "Permanently deleted attendance record (ID: {$id})");

            Log::info('Attendance permanently deleted', [
                'user_id' => Auth::id(),
                'attendance_id' => $id,
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'Attendance permanently deleted',
            ], 200);
        } catch (\Throwable $th) {
            Log::error('Failed to force delete attendance', [
                'user_id' => Auth::id(),
                'error' => $th->getMessage()
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to force delete attendance',
                'error' => $th->getMessage()
            ], 500);
        }
    }

    /**
     * Restore the specified soft-deleted attendance resource.
     */
    public function restore(string $id)
    {
        try {
            $attendance = Attendance::withTrashed()->find($id);

            if (!$attendance) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Attendance not found'
                ], 404);
            }

            if (!$attendance->trashed()) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Attendance is not deleted'
                ], 422);
            }

            $attendance->restore();

            $this->logActivity('RESTORE', 'Attendance', "Restored attendance record (ID: {$attendance->id})");

            Log::info('Attendance restored', [
                'user_id' => Auth::id(),
                'attendance_id' => $id,
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'Attendance restored successfully',
                'data' => $attendance,
            ], 200);
        } catch (\Throwable $th) {
            Log::error('Failed to restore attendance', [
                'user_id' => Auth::id(),
                'error' => $th->getMessage()
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to restore attendance',
                'error' => $th->getMessage()
            ], 500);
        }
    }

    /**
     * Daily Attendance Report
     */
    public function dailyReport(Request $request)
    {
        try {
            $date = $request->input('date', Carbon::today()->toDateString());

            // Validate date
            if (!strtotime($date)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Invalid date format. Use YYYY-MM-DD'
                ], 422);
            }

            // Get all users with their employees
            $users = $this->reportUsersQuery($request)->get();

            // Get attendance for the specific date
            $attendances = Attendance::whereDate('date', $date)
                ->get()
                ->keyBy('user_id');

            $corrections = $this->attendanceCorrections($attendances->pluck('id'));

            $reportData = [];
            $presentCount = 0;
            $absentCount = 0;
            $lateCount = 0;
            $onTimeCount = 0;
            $isHoliday = \App\Models\Holiday::isHoliday($date);

            foreach ($users as $user) {
                $attendance = $attendances->get($user->id);

                $status = 'absent';
                $clock_in = null;
                $clock_out = null;
                $working_hours = 0;
                $is_late = false;
                $is_on_time = false;
                $correction = null;

                $officeDays = $isHoliday ? 0 : 1;
                $presentDays = 0;
                $absentDays = 0;
                $lateDays = 0;

                if ($attendance) {
                    $status = $attendance->status ?? 'present';
                    $correction = $corrections->get($attendance->id);

                    // Get raw time values from attributes to avoid casting
                    $clock_in = $attendance->getRawOriginal('clock_in');
                    $clock_out = $attendance->getRawOriginal('clock_out');

                    // If raw value is datetime, extract just the time
                    if ($clock_in && strpos($clock_in, ' ') !== false) {
                        $clock_in = Carbon::parse($clock_in)->format('H:i:s');
                    }
                    if ($clock_out && strpos($clock_out, ' ') !== false) {
                        $clock_out = Carbon::parse($clock_out)->format('H:i:s');
                    }

                    $working_hours = $attendance->working_hours;

                    // Late: clocked in after 8:30 AM
                    if ($clock_in) {
                        try {
                            $clockInTime = Carbon::createFromFormat('H:i:s', $clock_in);
                            $officeStartTime = Carbon::createFromTime(8, 30, 0);

                            if ($clockInTime > $officeStartTime) {
                                $is_late = true;
                                $lateCount++;
                                $lateDays = 1;
                            } else {
                                $is_on_time = true;
                                $onTimeCount++;
                            }
                        } catch (\Exception $e) {
                            Log::warning('Failed to parse clock_in time', [
                                'user_id' => $user->id,
                                'clock_in' => $clock_in,
                                'error' => $e->getMessage()
                            ]);
                        }
                    }

                    if ($status === 'absent') {
                        $absentCount++;
                        $absentDays = $isHoliday ? 0 : 1;
                    } else {
                        $presentCount++;
                        $presentDays = 1;
                    }
                } else {
                    // Check if today is a holiday
                    if ($isHoliday) {
                        $status = 'holiday';
                    } else {
                        $status = 'absent';
                        $absentCount++;
                        $absentDays = 1;
                    }
                }

                $reportData[] = [
                    'user' => [
                        'id' => $user->id,
                        'name' => $user->name,
                        'email' => $user->email,
                        'employee' => $user->employee ? [
                            'id' => $user->employee->id,
                            'full_name' => $user->employee->full_name,
                            'employee_code' => $user->employee->employee_code,
                            'department' => $user->employee->department,
                        ] : null,
                    ],
                    'attendance' => [
                        'date' => $date,
                        'status' => $status,
                        'clock_in' => $clock_in,
                        'clock_out' => $clock_out,
                        'working_hours' => $working_hours,
                        'is_late' => $is_late,
                        'is_on_time' => $is_on_time,
                        'correction_reason' => $correction?->reason,
                        'correction_status' => $correction?->status,
                        'previous_clock_in' => $correction?->previous_clock_in ? Carbon::parse($correction->previous_clock_in)->format('H:i:s') : null,
                        'previous_clock_out' => $correction?->previous_clock_out ? Carbon::parse($correction->previous_clock_out)->format('H:i:s') : null,
                        'correction_previous_clock_in' => $correction?->previous_clock_in ? Carbon::parse($correction->previous_clock_in)->format('H:i:s') : null,
                        'correction_previous_clock_out' => $correction?->previous_clock_out ? Carbon::parse($correction->previous_clock_out)->format('H:i:s') : null,
                    ],
                    'summary' => [
                        'office_days' => $officeDays,
                        'present_days' => $presentDays,
                        'absent_days' => $absentDays,
                        'late_days' => $lateDays,
                        'note' => ($isHoliday && $attendance && in_array($status, ['present', 'half_day'], true))
                            ? 'Worked on holiday: ' . $date
                            : null,
                    ],
                ];
            }

            $summary = [
                'total_employees' => $users->count(),
                'present' => $presentCount,
                'absent' => $absentCount,
                'attendance_percentage' => $users->count() > 0
                    ? round(($presentCount / $users->count()) * 100, 2)
                    : 0,
                'on_time' => $onTimeCount,
                'late' => $lateCount,
                'late_percentage' => $presentCount > 0
                    ? round(($lateCount / $presentCount) * 100, 2)
                    : 0,
            ];

            Log::info('Daily attendance report generated', [
                'user_id' => Auth::id(),
                'date' => $date,
                'summary' => $summary
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'Daily attendance report retrieved successfully',
                'data' => [
                    'report_type' => 'daily',
                    'date' => $date,
                    'summary' => $summary,
                    'employees' => $reportData,
                ]
            ], 200);

        } catch (\Throwable $th) {
            Log::error('Failed to generate daily report', [
                'user_id' => Auth::id(),
                'error' => $th->getMessage(),
                'trace' => $th->getTraceAsString()
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to generate daily report: ' . $th->getMessage()
            ], 500);
        }
    }

    /**
     * Weekly Attendance Report
     */
    public function weeklyReport(Request $request)
    {
        try {
            // Get the date from request
            $date = $request->input('date', Carbon::today()->toDateString());

            $startOfWeek = Carbon::parse($date)->startOfWeek(Carbon::MONDAY)->toDateString();
            $endOfWeek = Carbon::parse($date)->endOfWeek(Carbon::SUNDAY)->toDateString();

            Log::info('Weekly report parameters', [
                'date' => $date,
                'start_of_week' => $startOfWeek,
                'end_of_week' => $endOfWeek
            ]);

            // Get all users
            $users = $this->reportUsersQuery($request)->get();

            // Get all dates in the week
            $weekDates = $this->getDateRange($startOfWeek, $endOfWeek);

            // Get all attendance for the week
            $attendances = Attendance::whereDate('date', '>=', $startOfWeek)
                ->whereDate('date', '<=', $endOfWeek)
                ->get()
                ->groupBy('user_id');

            $corrections = $this->attendanceCorrections($attendances->flatten()->pluck('id'));

            Log::info('Attendances found for week', [
                'count' => $attendances->count(),
                'attendance_ids' => $attendances->flatten()->pluck('id')->toArray(),
                'dates' => $attendances->flatten()->pluck('date')->toArray()
            ]);

            $reportData = [];
            $weeklySummary = [];
            $officeDaysInPeriod = collect($weekDates)->filter(fn ($d) => !\App\Models\Holiday::isHoliday($d))->count();

            foreach ($users as $user) {
                $userAttendances = $attendances->get($user->id) ?? collect();
                $weeklyAttendance = [];
                $presentDays = 0;
                $absentDays = 0;
                $lateDays = 0;
                $totalWorkingHours = 0;
                $holidayWorkDates = [];

                foreach ($weekDates as $weekDate) {
                    $attendance = $userAttendances->first(function ($item) use ($weekDate) {
                        $itemDate = $item->date instanceof Carbon ? $item->date->toDateString() : $item->date;
                        return $itemDate === $weekDate;
                    });

                    if ($attendance) {
                        $status = $attendance->status ?? 'present';
                        if ($status === 'absent') {
                            if (!\App\Models\Holiday::isHoliday($weekDate)) {
                                $absentDays++;
                            }
                        } else {
                            $presentDays++;
                        }
                        if (\App\Models\Holiday::isHoliday($weekDate) && in_array($status, ['present', 'half_day'], true)) {
                            $holidayWorkDates[] = $weekDate;
                        }
                        $totalWorkingHours += $attendance->working_hours ?? 0;

                        // Get raw time values
                        $clockIn = $attendance->getRawOriginal('clock_in');
                        $clockOut = $attendance->getRawOriginal('clock_out');

                        // Extract time if datetime
                        if ($clockIn && strpos($clockIn, ' ') !== false) {
                            $clockIn = Carbon::parse($clockIn)->format('H:i:s');
                        }
                        if ($clockOut && strpos($clockOut, ' ') !== false) {
                            $clockOut = Carbon::parse($clockOut)->format('H:i:s');
                        }

                        // Check if late (clocked in after 8:30 AM)
                        if ($clockIn) {
                            try {
                                $clockInTime = Carbon::createFromFormat('H:i:s', $clockIn);
                                $officeStartTime = Carbon::createFromTime(8, 30, 0);

                                if ($clockInTime > $officeStartTime) {
                                    $lateDays++;
                                }
                            } catch (\Exception $e) {
                                Log::warning('Failed to parse clock_in time', [
                                    'user_id' => $user->id,
                                    'clock_in' => $clockIn,
                                    'error' => $e->getMessage()
                                ]);
                            }
                        }

                        $weeklyAttendance[] = [
                            'date' => $weekDate,
                            'status' => $status,
                            'clock_in' => $clockIn,
                            'clock_out' => $clockOut,
                            'working_hours' => $attendance->working_hours,
                            'correction_reason' => $corrections->get($attendance->id)?->reason,
                            'correction_status' => $corrections->get($attendance->id)?->status,
                            'previous_clock_in' => $corrections->get($attendance->id)?->previous_clock_in ? Carbon::parse($corrections->get($attendance->id)->previous_clock_in)->format('H:i:s') : null,
                            'previous_clock_out' => $corrections->get($attendance->id)?->previous_clock_out ? Carbon::parse($corrections->get($attendance->id)->previous_clock_out)->format('H:i:s') : null,
                            'correction_previous_clock_in' => $corrections->get($attendance->id)?->previous_clock_in ? Carbon::parse($corrections->get($attendance->id)->previous_clock_in)->format('H:i:s') : null,
                            'correction_previous_clock_out' => $corrections->get($attendance->id)?->previous_clock_out ? Carbon::parse($corrections->get($attendance->id)->previous_clock_out)->format('H:i:s') : null,
                        ];
                    } else {
                        // Check if this date is a holiday
                        if (\App\Models\Holiday::isHoliday($weekDate)) {
                            $status = 'holiday';
                        } else {
                            $status = 'absent';
                            $absentDays++;
                        }

                        $weeklyAttendance[] = [
                            'date' => $weekDate,
                            'status' => $status,
                            'clock_in' => null,
                            'clock_out' => null,
                            'working_hours' => 0,
                            'correction_reason' => null,
                            'correction_status' => null,
                            'previous_clock_in' => null,
                            'previous_clock_out' => null,
                            'correction_previous_clock_in' => null,
                            'correction_previous_clock_out' => null,
                        ];
                    }
                }

                $attendancePercentage = count($weekDates) > 0
                    ? round(($presentDays / count($weekDates)) * 100, 2)
                    : 0;
                $note = count($holidayWorkDates) > 0
                    ? 'Worked on holiday: ' . implode(', ', array_values(array_unique($holidayWorkDates)))
                    : null;

                $reportData[] = [
                    'user' => [
                        'id' => $user->id,
                        'name' => $user->name,
                        'email' => $user->email,
                        'employee' => $user->employee ? [
                            'id' => $user->employee->id,
                            'full_name' => $user->employee->full_name,
                            'employee_code' => $user->employee->employee_code,
                            'department' => $user->employee->department,
                        ] : null,
                    ],
                    'weekly_attendance' => $weeklyAttendance,
                    'summary' => [
                        'office_days' => $officeDaysInPeriod,
                        'present_days' => $presentDays,
                        'absent_days' => $absentDays,
                        'late_days' => $lateDays,
                        'total_working_hours' => round($totalWorkingHours, 2),
                        'attendance_percentage' => $attendancePercentage,
                        'note' => $note,
                    ]
                ];

                // Accumulate for weekly summary
                $deptKey = $user->employee?->department_id ?? 'no_department';
                if (!isset($weeklySummary[$deptKey])) {
                    $weeklySummary[$deptKey] = [
                        'department_name' => $user->employee?->department->name ?? 'No Department',
                        'total_employees' => 0,
                        'total_present_days' => 0,
                        'total_absent_days' => 0,
                        'total_working_hours' => 0,
                    ];
                }

                $weeklySummary[$deptKey]['total_employees']++;
                $weeklySummary[$deptKey]['total_present_days'] += $presentDays;
                $weeklySummary[$deptKey]['total_absent_days'] += $absentDays;
                $weeklySummary[$deptKey]['total_working_hours'] += $totalWorkingHours;
            }

            // Calculate department averages
            foreach ($weeklySummary as &$dept) {
                $totalDays = $dept['total_employees'] * count($weekDates);
                $dept['attendance_percentage'] = $totalDays > 0
                    ? round(($dept['total_present_days'] / $totalDays) * 100, 2)
                    : 0;
                $dept['avg_working_hours'] = $dept['total_employees'] > 0
                    ? round($dept['total_working_hours'] / $dept['total_employees'], 2)
                    : 0;
            }

            return response()->json([
                'status' => 'success',
                'message' => 'Weekly attendance report retrieved successfully',
                'data' => [
                    'report_type' => 'weekly',
                    'week_start' => $startOfWeek,
                    'week_end' => $endOfWeek,
                    'total_days' => count($weekDates),
                    'department_summary' => array_values($weeklySummary),
                    'employees' => $reportData,
                ]
            ], 200);

        } catch (\Throwable $th) {
            Log::error('Failed to generate weekly report', [
                'user_id' => Auth::id(),
                'error' => $th->getMessage(),
                'trace' => $th->getTraceAsString()
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to generate weekly report: ' . $th->getMessage()
            ], 500);
        }
    }

    /**
     * Monthly Attendance Report
     */
    public function monthlyReport(Request $request)
    {
        try {
            // Get the month from request or use provided date
            $date = $request->input('date', Carbon::now()->toDateString());

            // Parse the date to get year and month
            $parsedDate = Carbon::parse($date);
            $year = $parsedDate->year;
            $month = $parsedDate->month;

            $startOfMonth = Carbon::createFromDate($year, $month, 1)->startOfMonth()->toDateString();
            $endOfMonth = Carbon::createFromDate($year, $month, 1)->endOfMonth()->toDateString();

            Log::info('Monthly report parameters', [
                'date' => $date,
                'year' => $year,
                'month' => $month,
                'start_of_month' => $startOfMonth,
                'end_of_month' => $endOfMonth
            ]);

            // Get all users
            $users = $this->reportUsersQuery($request)->get();

            // Get all dates in the month
            $monthDates = $this->getDateRange($startOfMonth, $endOfMonth);

            // Get all attendance for the month
            $attendances = Attendance::whereDate('date', '>=', $startOfMonth)
                ->whereDate('date', '<=', $endOfMonth)
                ->get()
                ->groupBy('user_id');

            $corrections = $this->attendanceCorrections($attendances->flatten()->pluck('id'));

            Log::info('Attendances found for month', [
                'count' => $attendances->count(),
                'attendance_ids' => $attendances->flatten()->pluck('id')->toArray(),
                'dates' => $attendances->flatten()->pluck('date')->toArray()
            ]);

            $reportData = [];
            $monthlySummary = [];
            $officeDaysInPeriod = collect($monthDates)->filter(fn ($d) => !\App\Models\Holiday::isHoliday($d))->count();

            foreach ($users as $user) {
                $userAttendances = $attendances->get($user->id) ?? collect();
                $monthlyAttendance = [];
                $presentDays = 0;
                $absentDays = 0;
                $lateDays = 0;
                $leaveDays = 0;
                $halfDays = 0;
                $totalWorkingHours = 0;
                $holidayWorkDates = [];

                foreach ($monthDates as $date) {
                    $attendance = $userAttendances->first(function ($item) use ($date) {
                        $itemDate = $item->date instanceof Carbon ? $item->date->toDateString() : $item->date;
                        return $itemDate === $date;
                    });

                    if ($attendance) {
                        $status = $attendance->status ?? 'present';

                        switch ($status) {
                            case 'present':
                                $presentDays++;
                                break;
                            case 'leave':
                                $leaveDays++;
                                break;
                            case 'half_day':
                                $halfDays++;
                                break;
                            case 'absent':
                                if (!\App\Models\Holiday::isHoliday($date)) {
                                    $absentDays++;
                                }
                                break;
                        }

                        if (\App\Models\Holiday::isHoliday($date) && in_array($status, ['present', 'half_day'], true)) {
                            $holidayWorkDates[] = $date;
                        }

                        $totalWorkingHours += $attendance->working_hours ?? 0;

                        // Get raw time values
                        $clockIn = $attendance->getRawOriginal('clock_in');
                        $clockOut = $attendance->getRawOriginal('clock_out');

                        // Extract time if datetime
                        if ($clockIn && strpos($clockIn, ' ') !== false) {
                            $clockIn = Carbon::parse($clockIn)->format('H:i:s');
                        }
                        if ($clockOut && strpos($clockOut, ' ') !== false) {
                            $clockOut = Carbon::parse($clockOut)->format('H:i:s');
                        }

                        // Check if late (clocked in after 8:30 AM)
                        if ($clockIn) {
                            try {
                                $clockInTime = Carbon::createFromFormat('H:i:s', $clockIn);
                                $officeStartTime = Carbon::createFromTime(8, 30, 0);

                                if ($clockInTime > $officeStartTime) {
                                    $lateDays++;
                                }
                            } catch (\Exception $e) {
                                Log::warning('Failed to parse clock_in time', [
                                    'user_id' => $user->id,
                                    'clock_in' => $clockIn,
                                    'error' => $e->getMessage()
                                ]);
                            }
                        }

                        $monthlyAttendance[] = [
                            'date' => $date,
                            'status' => $status,
                            'clock_in' => $clockIn,
                            'clock_out' => $clockOut,
                            'working_hours' => $attendance->working_hours,
                            'correction_reason' => $corrections->get($attendance->id)?->reason,
                            'correction_status' => $corrections->get($attendance->id)?->status,
                            'previous_clock_in' => $corrections->get($attendance->id)?->previous_clock_in ? Carbon::parse($corrections->get($attendance->id)->previous_clock_in)->format('H:i:s') : null,
                            'previous_clock_out' => $corrections->get($attendance->id)?->previous_clock_out ? Carbon::parse($corrections->get($attendance->id)->previous_clock_out)->format('H:i:s') : null,
                            'correction_previous_clock_in' => $corrections->get($attendance->id)?->previous_clock_in ? Carbon::parse($corrections->get($attendance->id)->previous_clock_in)->format('H:i:s') : null,
                            'correction_previous_clock_out' => $corrections->get($attendance->id)?->previous_clock_out ? Carbon::parse($corrections->get($attendance->id)->previous_clock_out)->format('H:i:s') : null,
                        ];
                    } else {
                        // Check if this date is a holiday
                        if (\App\Models\Holiday::isHoliday($date)) {
                            $status = 'holiday';
                        } else {
                            $status = 'absent';
                            $absentDays++;
                        }

                        $monthlyAttendance[] = [
                            'date' => $date,
                            'status' => $status,
                            'clock_in' => null,
                            'clock_out' => null,
                            'working_hours' => 0,
                            'correction_reason' => null,
                            'correction_status' => null,
                            'previous_clock_in' => null,
                            'previous_clock_out' => null,
                            'correction_previous_clock_in' => null,
                            'correction_previous_clock_out' => null,
                        ];
                    }
                }

                $totalPresentEquivalents = $presentDays + ($halfDays * 0.5);
                $attendancePercentage = count($monthDates) > 0
                    ? round(($totalPresentEquivalents / count($monthDates)) * 100, 2)
                    : 0;
                $note = count($holidayWorkDates) > 0
                    ? 'Worked on holiday: ' . implode(', ', array_values(array_unique($holidayWorkDates)))
                    : null;

                $reportData[] = [
                    'user' => [
                        'id' => $user->id,
                        'name' => $user->name,
                        'email' => $user->email,
                        'employee' => $user->employee ? [
                            'id' => $user->employee->id,
                            'full_name' => $user->employee->full_name,
                            'employee_code' => $user->employee->employee_code,
                            'department' => $user->employee->department,
                        ] : null,
                    ],
                    'monthly_attendance' => $monthlyAttendance,
                    'summary' => [
                        'office_days' => $officeDaysInPeriod,
                        'present_days' => $presentDays,
                        'absent_days' => $absentDays,
                        'leave_days' => $leaveDays,
                        'half_days' => $halfDays,
                        'late_days' => $lateDays,
                        'total_working_hours' => round($totalWorkingHours, 2),
                        'attendance_percentage' => $attendancePercentage,
                        'note' => $note,
                    ]
                ];

                // Accumulate for monthly summary
                $deptKey = $user->employee?->department_id ?? 'no_department';
                if (!isset($monthlySummary[$deptKey])) {
                    $monthlySummary[$deptKey] = [
                        'department_name' => $user->employee?->department->name ?? 'No Department',
                        'total_employees' => 0,
                        'total_present_days' => 0,
                        'total_absent_days' => 0,
                        'total_leave_days' => 0,
                        'total_half_days' => 0,
                        'total_late_days' => 0,
                        'total_working_hours' => 0,
                    ];
                }

                $monthlySummary[$deptKey]['total_employees']++;
                $monthlySummary[$deptKey]['total_present_days'] += $presentDays;
                $monthlySummary[$deptKey]['total_absent_days'] += $absentDays;
                $monthlySummary[$deptKey]['total_leave_days'] += $leaveDays;
                $monthlySummary[$deptKey]['total_half_days'] += $halfDays;
                $monthlySummary[$deptKey]['total_late_days'] += $lateDays;
                $monthlySummary[$deptKey]['total_working_hours'] += $totalWorkingHours;
            }

            // Calculate department averages
            foreach ($monthlySummary as &$dept) {
                $totalDays = $dept['total_employees'] * count($monthDates);
                $totalPresentEquivalents = $dept['total_present_days'] + ($dept['total_half_days'] * 0.5);
                $dept['attendance_percentage'] = $totalDays > 0
                    ? round(($totalPresentEquivalents / $totalDays) * 100, 2)
                    : 0;
                $dept['avg_working_hours'] = $dept['total_employees'] > 0
                    ? round($dept['total_working_hours'] / $dept['total_employees'], 2)
                    : 0;
            }

            Log::info('Monthly attendance report generated', [
                'user_id' => Auth::id(),
                'month' => $startOfMonth . ' to ' . $endOfMonth,
                'total_employees' => $users->count(),
                'total_attendances' => $attendances->count()
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'Monthly attendance report retrieved successfully',
                'data' => [
                    'report_type' => 'monthly',
                    'month' => $month,
                    'year' => $year,
                    'month_name' => Carbon::createFromDate($year, $month, 1)->format('F Y'),
                    'start_date' => $startOfMonth,
                    'end_date' => $endOfMonth,
                    'total_days' => count($monthDates),
                    'department_summary' => array_values($monthlySummary),
                    'employees' => $reportData,
                ]
            ], 200);

        } catch (\Throwable $th) {
            Log::error('Failed to generate monthly report', [
                'user_id' => Auth::id(),
                'error' => $th->getMessage(),
                'trace' => $th->getTraceAsString()
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to generate monthly report: ' . $th->getMessage()
            ], 500);
        }
    }

    /**
     * Submit an attendance update request to the reporting manager for approval.
     */
    private function submitAttendanceUpdateRequest(Attendance $attendance, $employee, $user, array $data, Request $request)
    {
        $dateStr = ($attendance->date instanceof Carbon)
            ? $attendance->date->toDateString()
            : Carbon::parse($attendance->date)->toDateString();

        $requestedClockIn = null;
        $requestedClockOut = null;

        if (isset($data['clock_in']) && $data['clock_in']) {
            $clockInTime = $data['clock_in'];
            if ($clockInTime instanceof Carbon) {
                $requestedClockIn = $clockInTime;
            } elseif (strlen($clockInTime) <= 8 && strpos($clockInTime, ':') !== false) {
                $requestedClockIn = Carbon::parse($dateStr . ' ' . $clockInTime);
            } else {
                $requestedClockIn = Carbon::parse($clockInTime);
            }
        }

        if (isset($data['clock_out']) && $data['clock_out']) {
            $clockOutTime = $data['clock_out'];
            if ($clockOutTime instanceof Carbon) {
                $requestedClockOut = $clockOutTime;
            } elseif (strlen($clockOutTime) <= 8 && strpos($clockOutTime, ':') !== false) {
                $requestedClockOut = Carbon::parse($dateStr . ' ' . $clockOutTime);
            } else {
                $requestedClockOut = Carbon::parse($clockOutTime);
            }
        }

        $previousClockIn = null;
        if ($attendance->clock_in) {
            $clockInStr = is_string($attendance->clock_in)
                ? $attendance->clock_in
                : $attendance->clock_in->format('H:i:s');
            $previousClockIn = Carbon::parse($dateStr . ' ' . $clockInStr);
        }

        $previousClockOut = null;
        if ($attendance->clock_out) {
            $clockOutStr = is_string($attendance->clock_out)
                ? $attendance->clock_out
                : $attendance->clock_out->format('H:i:s');
            $previousClockOut = Carbon::parse($dateStr . ' ' . $clockOutStr);
        }

        $reason = $request->input('reason', 'Attendance update requested by employee.');

        // If the employee already has a pending request for this day, update
        // that request instead of creating a duplicate. Approved/rejected
        // requests are left untouched, so a new request is created instead.
        $updateRequest = AttendanceUpdateRequest::where('employee_id', $employee->id)
            ->where('date', $dateStr)
            ->where('status', 'pending')
            ->orderByDesc('created_at')
            ->first();

        $isUpdate = (bool) $updateRequest;

        $payload = [
            'attendance_id'       => $attendance->id,
            'user_id'             => $user->id,
            'manager_id'          => $employee->reporting_manager_id,
            'requested_clock_in'  => $requestedClockIn,
            'requested_clock_out' => $requestedClockOut,
            'previous_clock_in'   => $previousClockIn,
            'previous_clock_out'  => $previousClockOut,
            'reason'              => $reason,
        ];

        if ($isUpdate) {
            $updateRequest->update($payload);
        } else {
            $updateRequest = AttendanceUpdateRequest::create(array_merge($payload, [
                'date'        => $dateStr,
                'employee_id' => $employee->id,
                'status'      => 'pending',
            ]));
        }

        $this->logActivity(
            $isUpdate ? 'UPDATE' : 'CREATE',
            'AttendanceUpdateRequest',
            ($isUpdate ? 'Updated' : 'Requested') . " attendance update for date {$dateStr} (Request ID: {$updateRequest->id})",
            $data
        );

        Log::info($isUpdate ? 'Attendance update request updated' : 'Attendance update requested', [
            'user_id'       => $user->id,
            'attendance_id' => $attendance->id,
            'request_id'    => $updateRequest->id
        ]);

        // Send email notification to the reporting manager
        try {
            $updateRequest->load('manager');
            $manager = $updateRequest->manager;
            if ($manager) {
                $managerEmail = $manager->email;
                if (empty($managerEmail)) {
                    $managerUser = User::where('employee_id', $manager->id)->first();
                    if ($managerUser) {
                        $managerEmail = $managerUser->email;
                    }
                }

                if (!empty($managerEmail)) {
                    $emailData = [
                        'manager_name'        => $manager->full_name ?? ($manager->f_name . ' ' . $manager->l_name),
                        'employee_name'       => $employee->full_name ?? ($employee->f_name . ' ' . $employee->l_name),
                        'date'                => $dateStr,
                        'requested_clock_in'  => $requestedClockIn ? $requestedClockIn->toTimeString() : null,
                        'requested_clock_out' => $requestedClockOut ? $requestedClockOut->toTimeString() : null,
                        'reason'              => $updateRequest->reason,
                        'is_update'           => $isUpdate,
                        'action_url'          => rtrim(config('app.frontend_url'), '/') . '/attendances/update-requests'
                    ];

                    \Illuminate\Support\Facades\Mail::to($managerEmail)->send(new \App\Mail\AttendanceUpdateRequestMail($emailData));
                    Log::info('Attendance update request email sent successfully to reporting manager', [
                        'manager_id'    => $manager->id,
                        'manager_email' => $managerEmail,
                        'request_id'    => $updateRequest->id
                    ]);
                } else {
                    Log::warning('Could not find email address for reporting manager', [
                        'manager_id' => $manager->id,
                        'request_id' => $updateRequest->id
                    ]);
                }
            }
        } catch (\Throwable $emailError) {
            Log::error('Failed to send attendance update request email to manager', [
                'error'      => $emailError->getMessage(),
                'request_id' => $updateRequest->id
            ]);
        }

        return response()->json([
            'status'  => 'success',
            'message' => $isUpdate
                ? 'Attendance update request updated and awaiting manager approval'
                : 'Attendance update request submitted for manager approval',
            'data'    => $updateRequest->load('manager')
        ], 202);
    }

    /**
     * Map attendance ids to their latest correction request. Approved requests
     * win over pending ones; rejected requests are ignored.
     */
    private function attendanceCorrections($attendanceIds)
    {
        $ids = collect($attendanceIds)->filter()->unique()->values();

        if ($ids->isEmpty()) {
            return collect();
        }

        $requests = AttendanceUpdateRequest::whereIn('attendance_id', $ids)
            ->whereIn('status', ['approved', 'pending'])
            ->orderBy('created_at')
            ->get();

        return $requests->groupBy('attendance_id')->map(function ($group) {
            return $group->where('status', 'approved')->sortByDesc('created_at')->first()
                ?? $group->sortByDesc('created_at')->first();
        });
    }

    /**
     * Build the user query used by the daily/weekly/monthly report endpoints.
     */
    private function reportUsersQuery(Request $request)
    {
        $query = User::with('employee.department')
            ->whereNotNull('employee_id')
            ->whereHas('employee', function ($employeeQuery) {
                $employeeQuery->where('is_active', true);
            })
            ->where(function ($typeQuery) {
                $typeQuery->whereNull('user_type')
                    ->orWhereNotIn('user_type', ['admin', 'development_admin']);
            });

        if ($request->filled('branch_id')) {
            $branchId = $request->input('branch_id');
            $query->whereHas('employee', function ($employeeQuery) use ($branchId) {
                $employeeQuery->where('branch_id', $branchId);
            });
        }

        if ($request->filled('department_id')) {
            $departmentId = $request->input('department_id');
            $query->whereHas('employee', function ($employeeQuery) use ($departmentId) {
                $employeeQuery->where('department_id', $departmentId);
            });
        }

        if ($request->filled('employee_ids')) {
            $employeeIds = $this->parseIdList($request->input('employee_ids'));
            if (empty($employeeIds)) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereIn('employee_id', $employeeIds);
            }
        }

        if ($request->filled('manager_id')) {
            $query->whereIn('employee_id', $this->teamEmployeeIds($request->input('manager_id')));
        }

        // Users with only the team permission must never receive company-wide reports.
        $this->applyTeamScope($query);

        return $query;
    }

    /**
     * Normalise a comma separated or array based list of ids.
     */
    private function parseIdList($value): array
    {
        $ids = is_array($value) ? $value : explode(',', (string) $value);

        return array_values(array_unique(array_filter(array_map(function ($id) {
            return is_numeric(trim((string) $id)) ? (int) trim((string) $id) : null;
        }, $ids))));
    }

    /**
     * Employee ids for a manager: the manager themselves plus their direct reports.
     */
    private function teamEmployeeIds($managerId): array
    {
        if (!is_numeric($managerId)) {
            return [];
        }

        $managerId = (int) $managerId;

        return Employee::where('reporting_manager_id', $managerId)
            ->pluck('id')
            ->push($managerId)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Restrict a query to the authenticated user's team when they do not have
     * company-wide attendance permissions (Attendance Index / View Company).
     */
    private function applyTeamScope($query)
    {
        $user = Auth::user();

        if (!$user) {
            return $query;
        }

        $hasCompanyScope = $user->hasAnyPermission(['Attendance Index', 'Attendance View Company']);

        if ($hasCompanyScope || !$user->hasPermissionTo('Attendance View Team')) {
            return $query;
        }

        if (!$user->employee_id) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn('employee_id', Employee::teamIdsFor((int) $user->employee_id));
    }

    /**
     * Get all dates between from_date and to_date
     */
    private function getDateRange($fromDate, $toDate): array
    {
        $dates = [];
        $current = strtotime($fromDate);
        $end = strtotime($toDate);

        while ($current <= $end) {
            $dates[] = date('Y-m-d', $current);
            $current = strtotime('+1 day', $current);
        }

        return $dates;
    }

    public function processRules(Request $request) {
        $date = $request->input('date', now()->toDateString());
        $employeeId = $request->input('employee_id');

        $this->executeProcessRules($date, $employeeId);
        
        return response()->json(['status' => 'success', 'message' => 'Rules processed successfully']);
    }

    public function executeProcessRules($date, $employeeId = null) {
        $query = Attendance::whereDate('date', '<=', $date)->orderBy('date', 'desc');
        if ($employeeId) {
            $query->where('employee_id', $employeeId);
        }

        // Group by user_id to correctly catch cases where employee_id was missing
        $attendances = $query->get()->groupBy('user_id');

        $shortLeaveDays = \App\Models\AttendanceSetting::getIntSetting('short_leave_consecutive_days', 2);
        $halfDayDays = \App\Models\AttendanceSetting::getIntSetting('half_day_consecutive_days', 4);
        $absentDays = \App\Models\AttendanceSetting::getIntSetting('absent_consecutive_days', 8);

        $shortLeaveType = \App\Models\AttendanceSetting::getIntSetting('short_leave_type_id');
        $halfDayType = \App\Models\AttendanceSetting::getIntSetting('half_day_leave_type_id');
        $absentType = \App\Models\AttendanceSetting::getIntSetting('absent_leave_type_id');
        $autoConvert = filter_var(\App\Models\AttendanceSetting::getSetting('auto_convert_late_to_leave', true), FILTER_VALIDATE_BOOLEAN);

        foreach ($attendances as $userId => $userAttendances) {
            if (!$userId) continue;

            $empId = $userAttendances->first()->employee_id;
            if (!$empId) {
                $user = User::with('employee')->find($userId);
                if ($user && $user->employee) {
                    $empId = $user->employee->id;
                }
            }

            $consecutiveLate = 0;
            $streakAttendances = []; // store attendances for this streak
            foreach ($userAttendances as $att) {
                // If it's a holiday, it doesn't break or increment the streak
                $attDate = ($att->date instanceof Carbon) ? $att->date->toDateString() : $att->date;
                if (\App\Models\Holiday::isHoliday($attDate)) {
                    continue;
                }

                if ($att->clock_in) {
                    if ($att->exceeds_grace_period || $att->late_minutes > 0) {
                        $consecutiveLate++;
                        $streakAttendances[] = $att;
                    } else {
                        break;
                    }
                } else {
                    break;
                }
            }

            if ($autoConvert && $consecutiveLate > 0) {
                $maxDay = max($absentDays, $halfDayDays, $shortLeaveDays);
                $targetLeaveType = null;
                $deduction = 0;

                if ($maxDay > 0) {
                    $effectiveLate = $consecutiveLate % $maxDay;
                    if ($effectiveLate === 0) {
                        $effectiveLate = $maxDay;
                    }

                    if ($absentDays > 0 && $effectiveLate === $absentDays) {
                        $targetLeaveType = $absentType;
                        $deduction = 1;
                    } elseif ($halfDayDays > 0 && $effectiveLate === $halfDayDays) {
                        $targetLeaveType = $halfDayType;
                        $deduction = 0.5;
                    } elseif ($shortLeaveDays > 0 && $effectiveLate === $shortLeaveDays) {
                        $targetLeaveType = $shortLeaveType;
                        $deduction = 0.25;
                    }
                }

                if ($targetLeaveType) {
                    $leaveQuery = \App\Models\Leave::where('from_date', $date)
                        ->where('leave_type_id', $targetLeaveType);
                    
                    if ($empId) {
                        $leaveQuery->where('employee_id', $empId);
                    } else {
                        $leaveQuery->where('user_id', $userId);
                    }
                    $existingLeave = $leaveQuery->first();

                    if ($existingLeave) {
                        // If leave already exists, just link it to the current attendance if not already linked
                        $triggeringAttendance = $streakAttendances[0] ?? null;
                        if ($triggeringAttendance && !$triggeringAttendance->converted_at) {
                            $newStatus = 'present';
                            if ($targetLeaveType == $absentType) {
                                $newStatus = 'absent';
                            } elseif ($targetLeaveType == $halfDayType) {
                                $newStatus = 'half_day';
                            } else {
                                $newStatus = 'late';
                            }

                            $triggeringAttendance->update([
                                'converted_at' => now(),
                                'converted_leave_type' => $targetLeaveType,
                                'status' => $newStatus
                            ]);
                        }
                    } else {
                        $approverId = Auth::id() ?? 1;
                        $approverEmpId = null;
                        $approver = User::with('employee')->find($approverId);
                        if ($approver && $approver->employee) {
                            $approverEmpId = $approver->employee->id;
                        }

                        $leave = \App\Models\Leave::create([
                            'employee_id' => $empId,
                            'user_id' => $userId,
                            'leave_type_id' => $targetLeaveType,
                            'from_date' => $date,
                            'to_date' => $date,
                            'reason' => "Auto-converted due to $consecutiveLate consecutive late days.",
                            'status' => 'approved',
                            'approved_by' => $approverEmpId,
                            'approved_at' => now()
                        ]);

                        // Update the latest attendance record that triggered this
                        $triggeringAttendance = $streakAttendances[0] ?? null;
                        if ($triggeringAttendance) {
                            $newStatus = 'present';
                            if ($targetLeaveType == $absentType) {
                                $newStatus = 'absent';
                            } elseif ($targetLeaveType == $halfDayType) {
                                $newStatus = 'half_day';
                            } else {
                                $newStatus = 'late';
                            }

                            $triggeringAttendance->update([
                                'converted_at' => now(),
                                'converted_leave_type' => $targetLeaveType,
                                'status' => $newStatus
                            ]);
                        }

                        $leaveTypeObj = \App\Models\LeaveType::find($targetLeaveType);
                        
                        $balanceQuery = [
                            'leave_type_id' => $targetLeaveType,
                            'year' => date('Y')
                        ];
                        if ($empId) {
                            $balanceQuery['employee_id'] = $empId;
                        } else {
                            $balanceQuery['user_id'] = $userId;
                        }

                        $balance = \App\Models\LeaveBalance::firstOrCreate(
                            $balanceQuery,
                            [
                                'user_id' => $userId,
                                'employee_id' => $empId,
                                'allocated' => $leaveTypeObj ? $leaveTypeObj->default_allocation : 0,
                                'used' => 0,
                                'balance' => $leaveTypeObj ? $leaveTypeObj->default_allocation : 0
                            ]
                        );

                        $balance->used += $deduction;
                        $balance->balance = $balance->allocated - $balance->used;
                        $balance->save();
                    }
                }
            }
        }
    }

    public function getAttendanceWithRules(Request $request) {
        return $this->index($request);
    }

    public function userAttendance($user_id, Request $request) {
        try {
            Log::info('userAttendance API called', [
                'requested_user_id' => $user_id,
                'auth_user_id' => Auth::id(),
            ]);

            // Full calendar mode: when year and month are provided, return all dates with status
            $year = $request->input('year');
            $month = $request->input('month');
            if ($year && $month) {
                return $this->userMonthlyCalendar($user_id, (int) $year, (int) $month, $request);
            }

            $perPage = $request->get('per_page', 15);
            $query = Attendance::byUser($user_id);

            if ($request->has('date')) {
                $query->byDate($request->date);
            }

            if ($request->has('from_date') && $request->has('to_date')) {
                $query->dateRange($request->from_date, $request->to_date);
            }

            $attendances = $query->with(['employee', 'user.employee'])->orderBy('date', 'desc')->paginate($perPage);

            Log::info('userAttendance API records retrieved', [
                'requested_user_id' => $user_id,
                'count' => $attendances->count(),
                'record_dates' => $attendances->pluck('date')->toArray(),
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'User attendances retrieved successfully',
                'data' => $attendances
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve user attendances',
                'error' => $th->getMessage()
            ], 500);
        }
    }

    private function userMonthlyCalendar($user_id, int $year, int $month, Request $request)
    {
        $startOfMonth = Carbon::createFromDate($year, $month, 1)->startOfMonth()->toDateString();
        $endOfMonth = Carbon::createFromDate($year, $month, 1)->endOfMonth()->toDateString();

        // Fetch holidays for the month
        $companyHolidays = Holiday::where('is_company_holiday', true)
            ->whereBetween('date', [$startOfMonth, $endOfMonth])
            ->pluck('date')
            ->map(fn($d) => $d instanceof Carbon ? $d->toDateString() : $d)
            ->toArray();

        // Fetch approved leaves for this user in the month
        $leaves = Leave::where('user_id', $user_id)
            ->where('status', 'approved')
            ->where('from_date', '<=', $endOfMonth)
            ->where('to_date', '>=', $startOfMonth)
            ->get(['from_date', 'to_date']);

        // Build a set of leave dates
        $leaveDates = [];
        foreach ($leaves as $leave) {
            $from = $leave->from_date instanceof Carbon ? $leave->from_date->toDateString() : Carbon::parse($leave->from_date)->toDateString();
            $to = $leave->to_date instanceof Carbon ? $leave->to_date->toDateString() : Carbon::parse($leave->to_date)->toDateString();
            $current = Carbon::parse($from);
            $end = Carbon::parse($to);
            while ($current->lte($end)) {
                $leaveDates[] = $current->toDateString();
                $current->addDay();
            }
        }
        $leaveDates = array_unique($leaveDates);

        // Fetch attendance records for this user in the month
        $attendances = Attendance::byUser($user_id)
            ->whereDate('date', '>=', $startOfMonth)
            ->whereDate('date', '<=', $endOfMonth)
            ->get()
            ->keyBy(fn($item) => $item->date instanceof Carbon ? $item->date->toDateString() : $item->date);

        $corrections = $this->attendanceCorrections($attendances->pluck('id'));

        // Generate all dates of the month
        $monthDates = $this->getDateRange($startOfMonth, $endOfMonth);
        $today = Carbon::today()->toDateString();
        $calendar = [];

        $presentCount = 0;
        $absentCount = 0;
        $lateCount = 0;
        $leaveCount = 0;
        $halfDayCount = 0;
        $holidayCount = 0;
        $weekendCount = 0;
        $totalWorkingHours = 0;

        foreach ($monthDates as $date) {
            $carbonDate = Carbon::parse($date);
            $dayOfWeek = $carbonDate->dayOfWeek; // 0=Sun, 6=Sat
            $isWeekend = ($dayOfWeek === 0 || $dayOfWeek === 6);
            $isFuture = $date > $today;

            $dayStatus = '';
            $attendance = $attendances->get($date);
            $clockIn = null;
            $clockOut = null;
            $workingHours = 0;

            // Determine status priority: weekend > holiday > leave > attendance record > absent
            if ($isWeekend) {
                $dayStatus = 'weekend';
                $weekendCount++;
            } elseif (in_array($date, $companyHolidays)) {
                $dayStatus = 'holiday';
                $holidayCount++;
            } elseif (in_array($date, $leaveDates)) {
                $dayStatus = 'leave';
                $leaveCount++;
            } elseif ($attendance) {
                $rawStatus = $attendance->status ?? 'present';
                $dayStatus = $rawStatus;

                $clockIn = $attendance->getRawOriginal('clock_in');
                $clockOut = $attendance->getRawOriginal('clock_out');
                if ($clockIn && strpos($clockIn, ' ') !== false) {
                    $clockIn = Carbon::parse($clockIn)->format('H:i:s');
                }
                if ($clockOut && strpos($clockOut, ' ') !== false) {
                    $clockOut = Carbon::parse($clockOut)->format('H:i:s');
                }
                $workingHours = (float) ($attendance->working_hours ?? 0);
                if ($workingHours <= 0 && $clockIn && $clockOut) {
                    $calcHours = Attendance::calculateWorkingHours($clockIn, $clockOut);
                    if ($calcHours > 0) {
                        $workingHours = $calcHours;
                    }
                }
                $workingHours = max(0, $workingHours);

                switch ($rawStatus) {
                    case 'present':
                        $presentCount++;
                        break;
                    case 'late':
                        $lateCount++;
                        break;
                    case 'half_day':
                        $halfDayCount++;
                        break;
                    case 'absent':
                        $absentCount++;
                        break;
                    default:
                        $presentCount++;
                }
                $totalWorkingHours += (float) $workingHours;
            } elseif ($isFuture) {
                $dayStatus = 'future';
            } else {
                $dayStatus = 'absent';
                $absentCount++;
            }

            $calendar[] = [
                'date' => $date,
                'day_name' => $carbonDate->format('D'),
                'day_of_week' => $dayOfWeek,
                'is_weekend' => $isWeekend,
                'is_future' => $isFuture,
                'is_today' => $date === $today,
                'status' => $dayStatus,
                'clock_in' => $clockIn,
                'clock_out' => $clockOut,
                'working_hours' => $clockIn ? $workingHours : 0,
                'has_record' => $attendance !== null,
                'attendance_id' => $attendance?->id,
                'correction_status' => $attendance ? $corrections->get($attendance->id)?->status : null,
                'correction_reason' => $attendance ? $corrections->get($attendance->id)?->reason : null,
                'previous_clock_in' => $attendance && $corrections->get($attendance->id)?->previous_clock_in ? Carbon::parse($corrections->get($attendance->id)->previous_clock_in)->format('H:i:s') : null,
                'previous_clock_out' => $attendance && $corrections->get($attendance->id)?->previous_clock_out ? Carbon::parse($corrections->get($attendance->id)->previous_clock_out)->format('H:i:s') : null,
                'correction_previous_clock_in' => $attendance && $corrections->get($attendance->id)?->previous_clock_in ? Carbon::parse($corrections->get($attendance->id)->previous_clock_in)->format('H:i:s') : null,
                'correction_previous_clock_out' => $attendance && $corrections->get($attendance->id)?->previous_clock_out ? Carbon::parse($corrections->get($attendance->id)->previous_clock_out)->format('H:i:s') : null,
            ];
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Monthly calendar retrieved successfully',
            'data' => [
                'year' => $year,
                'month' => $month,
                'total_days' => count($monthDates),
                'start_of_month' => $startOfMonth,
                'end_of_month' => $endOfMonth,
                'summary' => [
                    'present' => $presentCount,
                    'absent' => $absentCount,
                    'late' => $lateCount,
                    'leave' => $leaveCount,
                    'half_day' => $halfDayCount,
                    'holiday' => $holidayCount,
                    'weekend' => $weekendCount,
                    'total_working_hours' => round($totalWorkingHours, 2),
                ],
                'calendar' => $calendar,
            ],
        ], 200);
    }
}
