<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class PermissionsSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $permissions = [
            /* Access Management */
            ['name' => 'Permission Index', 'group_name' => 'Access Management Permissions'],
            ['name' => 'Permission Create', 'group_name' => 'Access Management Permissions'],
            ['name' => 'Permission Update', 'group_name' => 'Access Management Permissions'],
            ['name' => 'Permission Delete', 'group_name' => 'Access Management Permissions'],
            ['name' => 'Payroll Metrics', 'group_name' => 'Payroll Management Permissions'],

            ['name' => 'Role Index', 'group_name' => 'Access Management Permissions'],
            ['name' => 'Role Create', 'group_name' => 'Access Management Permissions'],
            ['name' => 'Role Update', 'group_name' => 'Access Management Permissions'],
            ['name' => 'Role Delete', 'group_name' => 'Access Management Permissions'],

            /* User Management */
            ['name' => 'User Index', 'group_name' => 'User Management Permissions'],
            ['name' => 'User Create', 'group_name' => 'User Management Permissions'],
            ['name' => 'User Update', 'group_name' => 'User Management Permissions'],
            ['name' => 'User Delete', 'group_name' => 'User Management Permissions'],
            ['name' => 'User Toggle Status', 'group_name' => 'User Management Permissions'],

            ['name' => 'Employee Index', 'group_name' => 'Employee Management Permissions'],
            ['name' => 'Employee Create', 'group_name' => 'Employee Management Permissions'],
            ['name' => 'Employee Update', 'group_name' => 'Employee Management Permissions'],
            ['name' => 'Employee Delete', 'group_name' => 'Employee Management Permissions'],
            ['name' => 'Employee Restore', 'group_name' => 'Employee Management Permissions'],
            ['name' => 'Employee Make Permanent', 'group_name' => 'Employee Management Permissions'],
            ['name' => 'Employee Terminate', 'group_name' => 'Employee Management Permissions'],
            ['name' => 'Employee Toggle Status', 'group_name' => 'Employee Management Permissions'],

            ['name' => 'Province Index', 'group_name' => 'Region Management Permissions'],
            ['name' => 'Province Create', 'group_name' => 'Region Management Permissions'],
            ['name' => 'Province Update', 'group_name' => 'Region Management Permissions'],
            ['name' => 'Province Delete', 'group_name' => 'Region Management Permissions'],
            ['name' => 'Province Toggle Status', 'group_name' => 'Region Management Permissions'],

            ['name' => 'Region Index', 'group_name' => 'Region Management Permissions'],
            ['name' => 'Region Create', 'group_name' => 'Region Management Permissions'],
            ['name' => 'Region Update', 'group_name' => 'Region Management Permissions'],
            ['name' => 'Region Delete', 'group_name' => 'Region Management Permissions'],
            ['name' => 'Region Toggle Status', 'group_name' => 'Region Management Permissions'],

            ['name' => 'Zonal Index', 'group_name' => 'Region Management Permissions'],
            ['name' => 'Zonal Create', 'group_name' => 'Region Management Permissions'],
            ['name' => 'Zonal Update', 'group_name' => 'Region Management Permissions'],
            ['name' => 'Zonal Delete', 'group_name' => 'Region Management Permissions'],
            ['name' => 'Zonal Toggle Status', 'group_name' => 'Region Management Permissions'],

            ['name' => 'Branch Index', 'group_name' => 'Region Management Permissions'],
            ['name' => 'Branch Create', 'group_name' => 'Region Management Permissions'],
            ['name' => 'Branch Update', 'group_name' => 'Region Management Permissions'],
            ['name' => 'Branch Delete', 'group_name' => 'Region Management Permissions'],
            ['name' => 'Branch Toggle Status', 'group_name' => 'Region Management Permissions'],

            ['name' => 'Designation Index', 'group_name' => 'Designation Management Permissions'],
            ['name' => 'Designation Create', 'group_name' => 'Designation Management Permissions'],
            ['name' => 'Designation Update', 'group_name' => 'Designation Management Permissions'],
            ['name' => 'Designation Delete', 'group_name' => 'Designation Management Permissions'],
            ['name' => 'Designation Toggle Status', 'group_name' => 'Designation Management Permissions'],

            ['name' => 'Department Index', 'group_name' => 'Department Management Permissions'],
            ['name' => 'Department Create', 'group_name' => 'Department Management Permissions'],
            ['name' => 'Department Update', 'group_name' => 'Department Management Permissions'],
            ['name' => 'Department Delete', 'group_name' => 'Department Management Permissions'],
            ['name' => 'Department Toggle Status', 'group_name' => 'Department Management Permissions'],

            ['name' => 'LeaveType Index', 'group_name' => 'Leave Management Permissions'],
            ['name' => 'LeaveType Create', 'group_name' => 'Leave Management Permissions'],
            ['name' => 'LeaveType Update', 'group_name' => 'Leave Management Permissions'],
            ['name' => 'LeaveType Delete', 'group_name' => 'Leave Management Permissions'],
            ['name' => 'LeaveType Toggle Status', 'group_name' => 'Leave Management Permissions'],

            ['name' => 'Leave Index', 'group_name' => 'Leave Management Permissions'],
            ['name' => 'Leave Create', 'group_name' => 'Leave Management Permissions'],
            ['name' => 'Leave Update', 'group_name' => 'Leave Management Permissions'],
            ['name' => 'Leave Delete', 'group_name' => 'Leave Management Permissions'],
            ['name' => 'Leave Approve', 'group_name' => 'Leave Management Permissions'],
            ['name' => 'Leave Reject', 'group_name' => 'Leave Management Permissions'],

            ['name' => 'Letter Index', 'group_name' => 'Letter Management Permissions'],
            ['name' => 'Letter Create', 'group_name' => 'Letter Management Permissions'],
            ['name' => 'Letter Update', 'group_name' => 'Letter Management Permissions'],
            ['name' => 'Letter Delete', 'group_name' => 'Letter Management Permissions'],
            ['name' => 'Letter Toggle Status', 'group_name' => 'Letter Management Permissions'],

            ['name' => 'Attendance Index', 'group_name' => 'Attendance Management Permissions'],
            ['name' => 'Attendance Create', 'group_name' => 'Attendance Management Permissions'],
            ['name' => 'Attendance Update', 'group_name' => 'Attendance Management Permissions'],
            ['name' => 'Attendance Delete', 'group_name' => 'Attendance Management Permissions'],
            ['name' => 'Attendance Report', 'group_name' => 'Attendance Management Permissions'],

            /* Attendance section access (sidebar pages) */
            ['name' => 'Attendance View Team', 'group_name' => 'Attendance Management Permissions'],
            ['name' => 'Attendance View Company', 'group_name' => 'Attendance Management Permissions'],
            ['name' => 'Attendance Correct', 'group_name' => 'Attendance Management Permissions'],
            ['name' => 'Attendance Update Requests', 'group_name' => 'Attendance Management Permissions'],
            ['name' => 'Attendance Update Requests All', 'group_name' => 'Attendance Management Permissions'],
            ['name' => 'Attendance Settings', 'group_name' => 'Attendance Management Permissions'],
            

            /* Employee Payroll Permissions */
            ['name' => 'Payroll View', 'group_name' => 'Payroll Management Permissions'],
            ['name' => 'Payroll Request', 'group_name' => 'Payroll Management Permissions'],
            ['name' => 'Payroll Print', 'group_name' => 'Payroll Management Permissions'],

            /* HR/Admin Payroll Permissions */
            ['name' => 'Payroll Approve', 'group_name' => 'Payroll Management Permissions'],
            ['name' => 'Payroll Reject', 'group_name' => 'Payroll Management Permissions'],
            ['name' => 'Payroll Generate', 'group_name' => 'Payroll Management Permissions'],
            ['name' => 'Payroll View All', 'group_name' => 'Payroll Management Permissions'],
            ['name' => 'Payroll Update', 'group_name' => 'Payroll Management Permissions'],
            ['name' => 'Payroll Process', 'group_name' => 'Payroll Management Permissions'],
            ['name' => 'Payroll Activate', 'group_name' => 'Payroll Management Permissions'],
            ['name' => 'Payroll Deduction Index', 'group_name' => 'Payroll Management Permissions'],
            ['name' => 'Payroll Deduction Create', 'group_name' => 'Payroll Management Permissions'],
            ['name' => 'Payroll Deduction Delete', 'group_name' => 'Payroll Management Permissions'],
            ['name' => 'Payroll Deduction Approve', 'group_name' => 'Payroll Management Permissions'],
            ['name' => 'Payroll Deduction Reject', 'group_name' => 'Payroll Management Permissions'],
            ['name' => 'Payroll Deduction Report', 'group_name' => 'Payroll Management Permissions'],

            /* Import Management */
            ['name' => 'Import Index', 'group_name' => 'Import Management Permissions'],
            ['name' => 'Bulk Import', 'group_name' => 'Import Management Permissions'],
            ['name' => 'Database Export', 'group_name' => 'Import Management Permissions'],
            ['name' => 'Database Import', 'group_name' => 'Import Management Permissions'],


            /* Activity Log Management */
            ['name' => 'Activity Log Index', 'group_name' => 'Activity Log Permissions'],
            ['name' => 'Activity Log Show', 'group_name' => 'Activity Log Permissions'],

            /* Geofence Management */
            ['name' => 'Geofence Manage', 'group_name' => 'Geofence Management Permissions'],
            ['name' => 'Open Location Manage', 'group_name' => 'Geofence Management Permissions'],

            /* Notification Permissions: which roles receive each kind of group notification */
            ['name' => 'Notification Password Change Request', 'group_name' => 'Notification Permissions'],
            ['name' => 'Notification Leave Request', 'group_name' => 'Notification Permissions'],
            ['name' => 'Notification Attendance Correction', 'group_name' => 'Notification Permissions'],
            ['name' => 'Notification Payroll Request', 'group_name' => 'Notification Permissions'],
            ['name' => 'Notification Open Location Request', 'group_name' => 'Notification Permissions'],

            /* Password change request actions */
            ['name' => 'Password Change Request Approve', 'group_name' => 'Password Change Request Permissions'],
            ['name' => 'Password Change Request Reject', 'group_name' => 'Password Change Request Permissions'],

            /* Bank & Purpose Code Management (CUS salary upload) */
            ['name' => 'Bank Index', 'group_name' => 'Bank Management Permissions'],
            ['name' => 'Bank Create', 'group_name' => 'Bank Management Permissions'],
            ['name' => 'Bank Update', 'group_name' => 'Bank Management Permissions'],
            ['name' => 'Bank Delete', 'group_name' => 'Bank Management Permissions'],
            ['name' => 'Bank Toggle Status', 'group_name' => 'Bank Management Permissions'],
            ['name' => 'PurposeCode Index', 'group_name' => 'Bank Management Permissions'],
            ['name' => 'PurposeCode Create', 'group_name' => 'Bank Management Permissions'],
            ['name' => 'PurposeCode Update', 'group_name' => 'Bank Management Permissions'],
            ['name' => 'PurposeCode Delete', 'group_name' => 'Bank Management Permissions'],
            ['name' => 'PurposeCode Toggle Status', 'group_name' => 'Bank Management Permissions'],
            ];

        foreach ($permissions as $permission) {
            Permission::firstOrCreate([
                'name' => $permission['name'],
                'group_name' => $permission['group_name'],
                'guard_name' => 'api',
            ]);
        }

        $role = Role::firstOrCreate(['guard_name' => 'api', 'name' => 'Super Admin']);

        $allPermissions = Permission::all();
        $role->syncPermissions($allPermissions);
    }
}
