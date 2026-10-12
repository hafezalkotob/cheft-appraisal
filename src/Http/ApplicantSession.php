<?php

namespace Cheft\Appraisal\Http;

use App\Support\MobileNumber;
use Cheft\Appraisal\Models\Applicant;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class ApplicantSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => __('auth.unauthenticated'),
                ], 401);
            }

            $destination = $request->isMethod('GET')
                ? $request->fullUrl()
                : route('appraisal.index');

            $request->session()->put('url.intended', $destination);

            return redirect()->route('login');
        }

        abort_if(
            $user->trashed() || $user->isRestricted(),
            403
        );

        abort_unless(
            $user->mobile_verified_at && is_string($user->mobile),
            403
        );

        $mobile = MobileNumber::normalize($user->mobile);

        $applicant = DB::transaction(function () use ($user, $mobile) {
            Applicant::firstOrCreate(
                ['mobile' => $mobile],
                [
                    'user_id' => $user->id,
                    'verified_at' => now(),
                ]
            );

            $applicant = Applicant::where('mobile', $mobile)
                ->lockForUpdate()
                ->firstOrFail();

            // پرونده‌های حساب دیگری به این کاربر منتقل نمی‌شوند.
            abort_if(
                $applicant->user_id !== null
                && (int) $applicant->user_id !== (int) $user->id,
                403
            );

            if ($applicant->user_id === null) {
                $applicant->user_id = $user->id;
            }

            if ($applicant->verified_at === null) {
                $applicant->verified_at = now();
            }

            if ($applicant->isDirty()) {
                $applicant->save();
            }

            return $applicant;
        });

        $request->attributes->set('applicant', $applicant);

        return $next($request);
    }
}