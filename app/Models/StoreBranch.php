<?php

namespace App\Models;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class StoreBranch extends Model
{
    protected $fillable = [
        'store_id', 'name', 'slug', 'address', 'street', 'landmark', 'landmark_image_url', 'barangay', 'city', 'district', 'latitude',
        'province', 'province_code', 'city_code', 'district_code', 'barangay_code', 'longitude', 'contact_number', 'is_main', 'operating_hours', 'status', 'guide_image_url',
        'verification_status', 'verified_at', 'verified_by', 'verification_note',
        // Set when the shop's plan allows fewer branch shops (App\Support\PlanLimits); status is then 'inactive'.
        'plan_locked_at',
    ];

    protected $casts = ['verified_at' => 'datetime', 'plan_locked_at' => 'datetime'];

    /** What the public may see: switched on by the shop AND location-checked by the System Admin. */
    public function scopeLive($query)
    {
        return $query->where('status', 'active')->where('verification_status', 'verified');
    }

    /**
     * The search screens' place filter, for `whereHas('branches' | 'store.branches', …)`: a district, one of its
     * barangays, and/or a street or landmark (`area`: the branch's address, landmark or barangay contains it; several
     * spellings separated by "|", e.g. "km. 5|km 5"). Live branches only. Null when the request names no place.
     */
    public static function placeFilter(Request $request): ?Closure
    {
        // Province → city/municipality (PSGC codes, e.g. 112300000 Davao del Norte → 112314000 Tagum), then a
        // Davao City district below that.
        $province = trim($request->string('province_code')->toString());
        $city = trim($request->string('city_code')->toString());
        $district = trim($request->string('district')->toString());
        $barangay = mb_strtolower(trim($request->string('barangay')->toString()));
        $terms = array_slice(array_filter(array_map(
            fn ($t) => mb_strtolower(trim($t)),
            explode('|', $request->string('area')->toString())
        ), fn ($t) => mb_strlen($t) >= 2), 0, 5);
        if ($province === '' && $city === '' && $district === '' && $barangay === '' && $terms === []) {
            return null;
        }

        return function ($branches) use ($province, $city, $district, $barangay, $terms) {
            $branches->live()
                ->when($province !== '', fn ($b) => $b->where('province_code', $province))
                ->when($city !== '', fn ($b) => $b->where('city_code', $city))
                ->when($district !== '', fn ($b) => $b->where('district', $district))
                ->when($barangay !== '', fn ($b) => $b->whereRaw('LOWER(barangay) = ?', [$barangay]))
                ->when($terms !== [], fn ($b) => $b->where(function ($w) use ($terms) {
                    foreach ($terms as $term) {
                        $like = '%'.addcslashes($term, '%_\\').'%';
                        $w->orWhereRaw('LOWER(address) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(landmark) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(barangay) LIKE ?', [$like]);
                    }
                }));
        };
    }

    public function store()
    {
        return $this->belongsTo(Store::class);
    }

    public function staffProfiles()
    {
        return $this->hasMany(StaffProfile::class);
    }

    public function manager()
    {
        return $this->hasOne(StaffProfile::class, 'store_branch_id')->where('is_branch_manager', true);
    }

    public function appointments()
    {
        return $this->hasMany(Appointment::class);
    }

    public function jobOrders()
    {
        return $this->hasMany(JobOrder::class);
    }
}
