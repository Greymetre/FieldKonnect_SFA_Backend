<?php

namespace App\Http\Controllers;
ini_set('max_execution_time', 18000);
set_time_limit(18000);

use Illuminate\Http\Request;
use App\Http\Requests\RoleRequest;
use Spatie\Permission\Models\Role;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpFoundation\Response;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

use DataTables;
use Validator;
use Gate;
use App\Models\User;
use App\Imports\RoleImport;
use App\Exports\RoleExport;
use App\Exports\RoleTemplate;

class RolesController extends Controller
{
    public function __construct() 
    {     
        $this->middleware('auth');   
        $this->roles = new Role();
        $this->users = new User();
        
    }
    public function index(Request $request)
    {
        abort_if(Gate::denies('role_access'), Response::HTTP_FORBIDDEN, '403 Forbidden');

        if ($request->ajax()) {
            if(auth()->user()->hasRole('superadmin')){
                $data = $this->roles->latest();
            }else{
                $data = $this->roles->where('id', '>', '1')->latest();    
            }
            
            return Datatables::of($data)
                    ->addIndexColumn()
                    ->editColumn('created_at', function($data)
                    {
                        return isset($data->created_at) ? showdatetimeformat($data->created_at) : '';
                    })
                    ->addColumn('action', function ($query) {
                        $btn = '';
                        // if(auth()->user()->can(['user_edit']))
                        // {
                            $btn = $btn.'<a href="'.url("roles/".$query->id.'/edit') .'" class="btn btn-info btn-just-icon btn-sm edit" id="'.encrypt($query->id).'" title="'.trans('panel.global.edit').' '.trans('panel.user.title_singular').'">
                                  <i class="material-icons">edit</i>
                                </a>';
                        //}
                        return '<div class="btn-group btn-group-sm" role="group" aria-label="Small button group">
                                        '.$btn.'
                                    </div>';
                    })
                    ->rawColumns(['action','added_by'])
                    ->make(true);
        }
        return view('roles.manager', $this->managerData($request));
    }

    /** Guard every role / permission in this app uses (see User::$guard_name). */
    private const GUARD = 'users';

    /** Permission name suffix => grid column. */
    private const ACTIONS = [
        'access' => 'view', 'view' => 'view', 'create' => 'create', 'edit' => 'edit', 'show' => 'show',
        'delete' => 'delete', 'active' => 'active', 'upload' => 'upload', 'download' => 'download', 'template' => 'template',
    ];

    /** Data for the Roles & Permissions screen. */
    private function managerData(Request $request): array
    {
        $isSuperadmin = auth()->user()->hasRole('superadmin');
        $permissions = Permission::where('guard_name', self::GUARD)->orderBy('name')->get(['id', 'name']);
        $userCounts = DB::table('model_has_roles')->selectRaw('role_id, COUNT(*) as total')->groupBy('role_id')->pluck('total', 'role_id');
        // Every role, whatever its guard (older roles were created with "web").
        $roles = Role::with('permissions:id')
            ->when(! $isSuperadmin, fn ($q) => $q->where('id', '>', 1)->where('name', '!=', 'superadmin'))
            ->orderBy('id')->get()
            ->map(fn (Role $role) => [
                'id' => $role->id,
                'name' => $role->name,
                'permissions' => $role->permissions->pluck('id')->map(fn ($id) => (int) $id)->values(),
                'users' => (int) ($userCounts[$role->id] ?? 0),
                'protected' => $role->id === 1 || strtolower($role->name) === 'superadmin',
            ])->values();

        return [
            'modules' => $this->permissionModules($permissions),
            'permissionCount' => $permissions->count(),
            'roles' => $roles,
            'selectedRole' => (int) $request->input('role') ?: ($roles->firstWhere('protected', false)['id'] ?? $roles->first()['id'] ?? null),
            'can' => [
                'edit' => auth()->user()->can('role_edit'),
                'create' => auth()->user()->can('role_create'),
                'delete' => auth()->user()->can('role_delete'),
                'superadmin' => $isSuperadmin,
            ],
        ];
    }

    /**
     * Group permission names into grid rows:
     *   "lead_task_create" => module "lead_task", column "create".
     * Names without a known action go to the "Other" column of the longest
     * matching module ("lead_task_close" => Lead Task / close), else to a
     * "Reports" row (…_report) or a row of their own.
     */
    private function permissionModules($permissions): array
    {
        $modules = [];
        $leftover = [];
        foreach ($permissions as $permission) {
            $name = $permission->name;
            $pos = strrpos($name, '_');
            $suffix = $pos !== false ? substr($name, $pos + 1) : null;
            $column = $suffix !== null ? (self::ACTIONS[$suffix] ?? null) : null;
            if ($column) {
                $key = substr($name, 0, $pos);
                // "x_view" next to "x_access": keep it, but as an extra.
                if (isset($modules[$key]['actions'][$column])) {
                    $modules[$key]['other'][] = ['id' => $permission->id, 'label' => $suffix, 'name' => $name];
                } else {
                    $modules[$key]['actions'][$column] = ['id' => $permission->id, 'name' => $name];
                }
            } else {
                $leftover[] = $permission;
            }
        }

        $keys = array_keys($modules);
        usort($keys, fn ($a, $b) => strlen($b) <=> strlen($a));
        foreach ($leftover as $permission) {
            $name = $permission->name;
            $owner = collect($keys)->first(fn ($key) => str_starts_with($name, $key.'_'));
            if ($owner) {
                $modules[$owner]['other'][] = ['id' => $permission->id, 'label' => str_replace('_', ' ', substr($name, strlen($owner) + 1)), 'name' => $name];
            } elseif (str_contains($name, 'report')) {
                $modules['__reports']['other'][] = ['id' => $permission->id, 'label' => str_replace('_', ' ', $name), 'name' => $name];
            } else {
                $modules[$name]['other'][] = ['id' => $permission->id, 'label' => 'allow', 'name' => $name];
            }
        }

        $rows = [];
        foreach ($modules as $key => $module) {
            $rows[] = [
                'key' => $key,
                'label' => $key === '__reports' ? 'Reports (other)' : ucwords(str_replace(['_', '-'], ' ', $key)),
                'actions' => $module['actions'] ?? (object) [],
                'other' => $module['other'] ?? [],
            ];
        }
        usort($rows, fn ($a, $b) => strcasecmp($a['label'], $b['label']));

        return $rows;
    }

    /** Save one role from the Roles & Permissions screen: name + permissions. */
    public function updatePermissions(Request $request, Role $role)
    {
        abort_if(Gate::denies('role_edit'), Response::HTTP_FORBIDDEN, '403 Forbidden');
        $protected = $role->id === 1 || strtolower($role->name) === 'superadmin';
        abort_if($protected && ! auth()->user()->hasRole('superadmin'), Response::HTTP_FORBIDDEN, 'Only a superadmin can change this role.');

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', \Illuminate\Validation\Rule::unique('roles', 'name')->where('guard_name', self::GUARD)->ignore($role->id)],
            'permissions' => ['array'],
            'permissions.*' => ['integer'],
        ]);
        $ids = Permission::where('guard_name', self::GUARD)->whereIn('id', $data['permissions'] ?? [])->pluck('id');

        DB::transaction(function () use ($role, $data, $ids, $protected) {
            // Older roles were saved with the "web" guard; users and permissions use "users".
            $role->guard_name = self::GUARD;
            if (! $protected) {
                $role->name = trim($data['name']);
            }
            $role->save();
            $role->permissions()->sync($ids);
        });
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        return response()->json([
            'message' => 'Permissions saved for '.$role->name.'.',
            'role' => ['id' => $role->id, 'name' => $role->name, 'permissions' => $ids->map(fn ($id) => (int) $id)->values()],
        ]);
    }

    public function create()
    {
        //abort_if(Gate::denies('role_create'), Response::HTTP_FORBIDDEN, '403 Forbidden');
        // if(Auth::user()->hasRole('superadmin'))
        // {
        //     $permissions = Permission::pluck('name', 'id');
        // }
        // else
        // {
        //     $permissions = Permission::whereIn('id',Auth::user()->getAllPermissions()->pluck('id'))->pluck('name', 'id');
        // }
                            // $permissions = Permission::pluck('name', 'id');
                            // return view('roles.create', compact('permissions'));


        return redirect()->route('roles.index');

    }

    public function store(Request $request)
{
        abort_if(Gate::denies('role_create'), Response::HTTP_FORBIDDEN, '403 Forbidden');
        $request->validate([
            'name' => ['required', 'string', 'max:100', \Illuminate\Validation\Rule::unique('roles', 'name')->where('guard_name', self::GUARD)],
        ]);

        // Same guard as the users (User::$guard_name), so permissions can be attached.
        $role = Role::create(['name' => trim($request->name), 'guard_name' => self::GUARD]);
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Role created.',
                'role' => ['id' => $role->id, 'name' => $role->name, 'permissions' => [], 'users' => 0, 'protected' => false],
            ]);
        }

        return redirect()->route('roles.index', ['role' => $role->id])->with('success', 'Role created successfully');
}


    public function edit(Role $role)
    {
        abort_if(Gate::denies('role_edit'), Response::HTTP_FORBIDDEN, '403 Forbidden');
        // if(Auth::user()->hasRole('superadmin'))
        // {
        //     $permissions = Permission::pluck('name', 'id');
        // }
        // else
        // {
        //     $permissions = Permission::whereIn('id',Auth::user()->getAllPermissions()->pluck('id'))->pluck('name', 'id');
        // }
        return redirect()->route('roles.index', ['role' => $role->id]);
    }
    public function update(Request $request, Role $role)
    {
        $oldpermissions = DB::table('role_has_permissions')->where('role_id', $role['id'])->pluck('permission_id')->toArray();
        $role->update($request->all());
        $role->permissions()->sync($request->input('permissions', []));
        // $newpermissions = $request['permissions'];
        // $changes = array_merge(array_diff($newpermissions, $oldpermissions), array_diff($oldpermissions, $newpermissions));
        // $permissions = Permission::whereIn('id',$request['permissions'])->select('name','guard_name')->get();
        // $all_user_ids = DB::table('model_has_roles')->where('role_id', '=', $role->id)->pluck('model_id')->toArray();
        
        return redirect()->route('roles.index');
    }
    public function show(Role $role)
    {
        abort_if(Gate::denies('role_show'), Response::HTTP_FORBIDDEN, '403 Forbidden');

        $role->load('permissions');

        return view('roles.show', compact('role'));
    }

    public function destroy(Role $role)
    {
        abort_if(Gate::denies('role_delete'), Response::HTTP_FORBIDDEN, '403 Forbidden');

        $users = DB::table('model_has_roles')->where('role_id', $role->id)->count();
        $error = match (true) {
            $role->id === 1 || strtolower($role->name) === 'superadmin' => 'The superadmin role cannot be removed.',
            $users > 0 => 'This role is given to '.$users.' '.($users === 1 ? 'user' : 'users').'. Move them to another role first.',
            default => null,
        };
        if ($error) {
            return request()->expectsJson() ? response()->json(['message' => $error], 422) : back()->with('error', $error);
        }

        $role->delete();
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        return request()->expectsJson() ? response()->json(['message' => 'Role removed.']) : back();

    }

    public function massDestroy(MassDestroyRoleRequest $request)
    {
        Role::whereIn('id', request('ids'))->delete();

        return response(null, Response::HTTP_NO_CONTENT);

    }

    public function upload(Request $request) 
    {
      abort_if(Gate::denies('role_upload'), Response::HTTP_FORBIDDEN, '403 Forbidden');
        if (ob_get_contents()) ob_end_clean();
        ob_start();
        Excel::import(new RoleImport,request()->file('import_file'));
        return back();
    }
    public function download()
    {
      abort_if(Gate::denies('role_download'), Response::HTTP_FORBIDDEN, '403 Forbidden');
        if (ob_get_contents()) ob_end_clean();
        ob_start();
        return Excel::download(new RoleExport, 'roles.xlsx');
    }
    public function template()
    {
      abort_if(Gate::denies('role_template'), Response::HTTP_FORBIDDEN, '403 Forbidden');
        if (ob_get_contents()) ob_end_clean();
        ob_start();
        return Excel::download(new RoleTemplate, 'roles.xlsx');
    }
    public function savePermissions(Request $request)
{
    abort_if(Gate::denies('role_edit'), Response::HTTP_FORBIDDEN, '403 Forbidden');
    // permissions[role_id] => [permission_ids]
    foreach ($request->permissions as $roleId => $permissionIds) {
        $role = Role::find($roleId);

        if ($role) {
            $role->permissions()->sync($permissionIds ?? []);
        }
    }

    return redirect()->back()->with('success', 'Permissions updated successfully');
}

}
