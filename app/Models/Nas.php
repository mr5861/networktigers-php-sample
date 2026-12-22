<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** RADIUS client (the MikroTik router). Read by FreeRADIUS at startup. */
class Nas extends Model
{
    protected $table = 'nas';

    public $timestamps = false;

    protected $fillable = ['nasname', 'shortname', 'type', 'ports', 'secret', 'server', 'community', 'description'];

    protected $hidden = ['secret'];
}