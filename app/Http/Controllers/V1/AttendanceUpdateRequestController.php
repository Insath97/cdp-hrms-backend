<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

use App\Models\Attendance;
use App\Models\AttendanceUpdateRequest;
use App\Http\Controllers\V1\AttendanceController;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

class AttendanceUpdateRequestController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            new Middleware('permission:Attendance Update Requests|Attendance Update|Attendance Update Requests All', only: ['index', 'listAll', 'show']),
            new Middleware('permission:Attendance Update Requests|Attendance Update', only: ['approve', 'reject']),
        ];
    }

    /**
     * Users with this permission can see every update request, not just the
     * requests where they are the reporting manager.
     */
    private function canViewAllRequests($user): bool
    {
        return $user->hasRole('Super Admin')
            || $user->getAllPermissions()->contains('name', 'Attendance Update Requests All');
    }

    /**
     * Display a listing of the requests.
     */
    public function index(Request $request)
    {
        try {
            $user = Auth::user();
            $employee = $user->employee;
            $query = AttendanceUpdateRequest::with(['attendance', 'user', 'employee', 'manager', 'approvedByUser', 'rejectedByUser']);

            // Super Admins and users with the "all" permission see every request.
            if (!$this->canViewAllRequests($user)) {
                if (!$employee) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Employee record not found'
                    ], 404);
                }
                $query->where('manager_id', $employee->id);
            }

            if ($request->has('status')) {
                $query->where('status', $request->status);
            }

            $requests = $query->orderBy('created_at', 'desc')->paginate($request->get('per_page', 15));

            return response()->json([
                'status' => 'success',
                'message' => 'Requests retrieved successfully',
                'data' => $requests
            ], 200);
        } catch (\Throwable $th) {
            Log::error('Failed to retrieve attendance update requests', [
                'error' => $th->getMessage()
            ]);
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve requests',
                'error' => $th->getMessage()
            ], 500);
        }
    }

    /**
     * Return every request (no pagination) for tabs that split the full list
     * into pending and history on the client.
     */
    public function listAll(Request $request)
    {
        try {
            $user = Auth::user();
            $employee = $user->employee;
            $query = AttendanceUpdateRequest::with(['attendance', 'user', 'employee', 'manager', 'approvedByUser', 'rejectedByUser']);

            // Same visibility rule as index(): managers see their team, while
            // the "all" permission (and Super Admin) sees every request.
            if (!$this->canViewAllRequests($user)) {
                if (!$employee) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Employee record not found'
                    ], 404);
                }
                $query->where('manager_id', $employee->id);
            }

            if ($request->has('status')) {
                $query->where('status', $request->status);
            }

            return response()->json([
                'status' => 'success',
                'message' => 'Requests retrieved successfully',
                'data' => $query->orderBy('created_at', 'desc')->get()
            ], 200);
        } catch (\Throwable $th) {
            Log::error('Failed to list all attendance update requests', [
                'error' => $th->getMessage()
            ]);
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve requests',
                'error' => $th->getMessage()
            ], 500);
        }
    }

    /**
     * Display the specified request.
     */
    public function show(string $id)
    {
        try {
            $user = Auth::user();
            $query = AttendanceUpdateRequest::with(['attendance', 'user', 'employee', 'manager', 'approvedByUser', 'rejectedByUser']);

            if (!$this->canViewAllRequests($user)) {
                $employee = $user->employee;
                if (!$employee) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Employee record not found'
                    ], 404);
                }
                $query->where('manager_id', $employee->id);
            }

            $updateRequest = $query->find($id);

            if (!$updateRequest) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Request not found'
                ], 404);
            }

            return response()->json([
                'status' => 'success',
                'data' => $updateRequest
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to retrieve request',
                'error' => $th->getMessage()
            ], 500);
        }
    }

    /**
     * Approve the request and apply changes to Attendance.
     */
    public function approve(string $id)
    {
        try {
            $updateRequest = AttendanceUpdateRequest::find($id);

            if (!$updateRequest) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Request not found'
                ], 404);
            }

            if ($updateRequest->status !== 'pending') {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Request is already ' . $updateRequest->status
                ], 400);
            }

            $user = Auth::user();
            $employee = $user->employee;

            // Authorization check
            if (!$user->hasRole('Super Admin') && $updateRequest->manager_id !== ($employee->id ?? null)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Unauthorized to approve this request'
                ], 403);
            }

            $attendance = $updateRequest->attendance;

            // Apply requested changes
            $data = [];
            if ($updateRequest->requested_clock_in) {
                $data['clock_in'] = $updateRequest->requested_clock_in;
            }
            if ($updateRequest->requested_clock_out) {
                $data['clock_out'] = $updateRequest->requested_clock_out;
            }

            // Recalculate late minutes and working hours
            $gracePeriod = \App\Models\AttendanceSetting::getIntSetting('grace_period_minutes', 5);
            $officeStartStr = \App\Models\AttendanceSetting::getSetting('office_start_time', '09:00:00');

            if (isset($data['clock_in'])) {
                $clockIn = Carbon::parse($data['clock_in']);
                $dateStr = $attendance->date instanceof Carbon ? $attendance->date->toDateString() : $attendance->date;
                $officeStartDateTime = Carbon::parse($dateStr . ' ' . $officeStartStr);

                if ($clockIn > $officeStartDateTime) {
                    $lateMinutes = (int) $officeStartDateTime->diffInMinutes($clockIn);
                    $data['late_minutes'] = $lateMinutes;
                    $data['exceeds_grace_period'] = ($lateMinutes > $gracePeriod) ? 1 : 0;
                } else {
                    $data['late_minutes'] = 0;
                    $data['exceeds_grace_period'] = 0;
                }
            }

            if (isset($data['clock_out'])) {
                $clock_in = $data['clock_in'] ?? $attendance->clock_in;
                $data['working_hours'] = Attendance::calculateWorkingHours($clock_in, $data['clock_out']);
                $data['status'] = 'present';
            } elseif (isset($data['clock_in'])) {
                $data['status'] = 'present';
            }

            // Preserve the clock times that are about to be overwritten so the
            // correction request keeps a record of the original values. The
            // attendances table stores TIME only, so anchor them to the date.
            $attendanceDate = ($attendance->date instanceof Carbon)
                ? $attendance->date->toDateString()
                : Carbon::parse($attendance->date)->toDateString();

            $previousClockIn = null;
            if ($attendance->clock_in) {
                $clockInStr = is_string($attendance->clock_in)
                    ? $attendance->clock_in
                    : $attendance->clock_in->format('H:i:s');
                $previousClockIn = Carbon::parse($attendanceDate . ' ' . $clockInStr);
            }

            $previousClockOut = null;
            if ($attendance->clock_out) {
                $clockOutStr = is_string($attendance->clock_out)
                    ? $attendance->clock_out
                    : $attendance->clock_out->format('H:i:s');
                $previousClockOut = Carbon::parse($attendanceDate . ' ' . $clockOutStr);
            }

            $attendance->update($data);

            // If an auto-marked absent leave exists for this date, clean it up and refund balance
            $autoLeave = \App\Models\Leave::where('user_id', $attendance->user_id)
                ->where('from_date', '<=', $attendanceDate)
                ->where('to_date', '>=', $attendanceDate)
                ->where('reason', 'Auto-marked: absent without leave request.')
                ->where('status', 'approved')
                ->first();

            if ($autoLeave) {
                $balance = \App\Models\LeaveBalance::where('employee_id', $autoLeave->employee_id)
                    ->where('leave_type_id', $autoLeave->leave_type_id)
                    ->where('year', Carbon::parse($attendanceDate)->year)
                    ->first();
                if ($balance) {
                    $balance->used = max(0, (float) $balance->used - 1);
                    $balance->balance = round((float) $balance->allocated - (float) $balance->used, 2);
                    $balance->save();
                }
                $autoLeave->delete();
            }

            // Update request status
            $updateRequest->update([
                'status' => 'approved',
                'approved_by' => $user->id,
                'approved_at' => now(),
                'previous_clock_in' => $previousClockIn,
                'previous_clock_out' => $previousClockOut
            ]);

            // Trigger rule processing
            $dateStr = ($attendance->date instanceof Carbon) ? $attendance->date->toDateString() : Carbon::parse($attendance->date)->toDateString();
            (new AttendanceController())->executeProcessRules($dateStr, $attendance->employee_id);

            Log::info('Attendance update request approved', [
                'request_id' => $updateRequest->id,
                'attendance_id' => $attendance->id,
                'approved_by' => Auth::id()
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'Attendance update request /approved and changes applied',
                'data' => $attendance->load('employee', 'user')
            ], 200);
        } catch (\Throwable $th) {
            Log::error('Failed to approve attendance update request', [
                'error' => $th->getMessage()
            ]);
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to approve request',
                'error' => $th->getMessage()
            ], 500);
        }
    }

    /**
     * Reject the request.
     */
    public function reject(Request $request, string $id)
    {
        try {
            $updateRequest = AttendanceUpdateRequest::find($id);

            if (!$updateRequest) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Request not found'
                ], 404);
            }

            if ($updateRequest->status !== 'pending') {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Request is already ' . $updateRequest->status
                ], 400);
            }

            $user = Auth::user();
            $employee = $user->employee;

            // Authorization check
            if (!$user->hasRole('Super Admin') && $updateRequest->manager_id !== ($employee->id ?? null)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Unauthorized to reject this request'
                ], 403);
            }

            $updateRequest->update([
                'status' => 'rejected',
                'rejected_by' => $user->id,
                'rejected_at' => now(),
                'rejection_reason' => $request->input('reason') // Save the rejection reason here
            ]);

            Log::info('Attendance update request rejected', [
                'request_id' => $updateRequest->id,
                'rejected_by' => Auth::id()
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'Attendance update request rejected'
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to reject request',
                'error' => $th->getMessage()
            ], 500);
        }
    }
}
