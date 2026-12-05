<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

use App\Models\User;
use App\Models\Art;
use App\Models\AIArt;

class ProfileController extends Controller
{
    //
    public function index($id) {
        $user = User::findOrFail($id);

        $previousUrl = url()->previous();
        if (str_contains($previousUrl, '/arts/')) {
            session(['from_art' => true]);
        } else {
            session()->forget('from_art');
        }

        // Для прямых заходов устанавливаем реферер по умолчанию
        if (!session()->has('profile_referrer')) {
            session(['profile_referrer' => route('map')]);
        }
        
        $approvedArts = $user->arts()
            ->where('request_status', 'approved')
            ->get();

        $pendingArts = $user->arts()
            ->where('request_status', 'pending')
            ->get();

        $rejectedArts = $user->arts()
            ->where('request_status', 'rejected')
            ->get();

        // [18] По инструкции «модерирующиеся» — это is_published + pending.
        // Но галерейная публикация без координат тоже имеет is_published=true
        // и request_status='pending' (дефолт колонки), поэтому такие работы
        // ошибочно попадали бы в «на модерации карты». Требуем координаты.
        // Правильнее — nullable request_status или отдельный draft-статус.
        // [18a] В инструкции «опубликованные» = is_published + approved, но это
        // теряет работы, опубликованные только в галерею: у них нет координат,
        // а request_status остаётся дефолтным 'pending'. Поэтому добавляем
        // второй допустимый вариант — pending без координат (галерея).
        $approvedAiArts = AIArt::where('user_id', $user->id)
            ->where('is_published', true)
            ->where('status', AIArt::STATUS_READY)
            ->where(function ($query) {
                $query->where('request_status', AIArt::REQUEST_APPROVED)
                    ->orWhere(function ($query) {
                        $query->where('request_status', AIArt::REQUEST_PENDING)
                            ->whereNull('lat')
                            ->whereNull('lng');
                    });
            })
            ->get();

        $pendingAiArts = AIArt::where('user_id', $user->id)
            ->where('is_published', true)
            ->where('request_status', AIArt::REQUEST_PENDING)
            ->where('status', AIArt::STATUS_READY)
            ->whereNotNull('lat')
            ->whereNotNull('lng')
            ->get();

        $rejectedAiArts = AIArt::where('user_id', $user->id)
            ->where('is_published', true)
            ->where('request_status', AIArt::REQUEST_REJECTED)
            ->where('status', AIArt::STATUS_READY)
            ->get();

        return view('profile', compact(
            'user',
            'approvedArts',
            'pendingArts',
            'rejectedArts',
            'approvedAiArts',
            'pendingAiArts',
            'rejectedAiArts'
        ));
    }

}
