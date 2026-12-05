<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Http\Request;

use App\Models\ReportArt;
use App\Models\Art;
use App\Models\AIArt;

class ModeratorController extends Controller
{
    // Показать форму жалобы
    public function artReportCreate(Art $art)
    {
        return view('reports.create', compact('art'));
    }

    // Сохранить жалобу
    public function artReportStore(Request $request, Art $art)
    {
        $request->validate([
            'reason' => 'required|string|max:1000',
        ]);

        ReportArt::create([
            'user_id' => Auth::id(),
            'art_id' => $art->id,
            'reason' => $request->reason,
            'status' => 'pending'
        ]);

        return redirect()->route('art.show', $art->id)
            ->with('success', 'Жалоба успешно отправлена');
    }

    // Список жалоб (для админов)
    
    public function ModerationPanel() {
        if (!auth()->user()->isModerator()) {
            return redirect()->route('map');
        }

        $activeTab = request()->get('tab', 'requests');

        return view('moderation.panel', [
            'arts' => Art::where('request_status', 'pending')->get(),
            'reports' => ReportArt::with(['user', 'art'])
                ->where('status', 'pending')
                ->orderBy('created_at', 'desc')
                ->get(),
            // [14] В инструкции фильтр только по is_published + pending + ready.
            // Но при публикации «в галерею» без координат is_published тоже true,
            // а request_status по умолчанию 'pending'. Такая работа попала бы в
            // очередь модерации карты, хотя её никуда не размещали. Поэтому
            // дополнительно требуем координаты. Долгосрочно правильнее сделать
            // request_status nullable (NULL = «на карту не отправлялся»).
            'aiArts' => AIArt::where('is_published', true)
                ->where('request_status', 'pending')
                ->where('status', AIArt::STATUS_READY)
                ->whereNotNull('lat')
                ->whereNotNull('lng')
                ->with('user')
                ->orderBy('created_at')
                ->get(),
            'activeTab' => $activeTab
        ]);
    }

    public function artModerate(Art $art) {
        if (!auth()->user()->isModerator()) {
            return redirect()->route('map');
        }
        $art->load(['user', 'additionalImages']);
        $editable = auth()->check() && (auth()->id() === $art->user_id || auth()->user()->isModerator());

        return view('arts.moderate', [
            'art' => $art,
            'editable' => $editable,
            'additionalImages' => $art->additionalImages
        ]);
    }

    public function artApprove(Art $art) {
        if (!auth()->user()->isModerator()) {
            return redirect()->route('map');
        }
        $art->update(['request_status' => 'approved']);
        return redirect()->route('moderation')->with('success', 'Art approved');
    }

    public function artReject(Art $art) {
        if (!auth()->user()->isModerator()) {
            return redirect()->route('map');
        }
        $art->update(['request_status' => 'rejected']);
        return redirect()->route('moderation')->with('success', 'Art rejected');
    }

    public function resolveByDeletingArt(ReportArt $report)
    {
        if (!auth()->user()->isModerator()) {
            return redirect()->route('map');
        }

        // Удаляем арт и отклоняем жалобу
        $art = $report->art;
        $art->delete();
        $art->reports()->update(['status' => 'approved']);

        return back()->with('success', 'Арт удален и жалоба отклонена');
    }

    public function resolveByRejectingReport(ReportArt $report)
    {
        if (!auth()->user()->isModerator()) {
            return redirect()->route('map');
        }

        // Отклоняем жалобу без удаления арта
        $report->update(['status' => 'rejected']);

        return back()->with('success', 'Жалоба отклонена');
    }

    // --- Модерация AI-артов ---

    public function aiModerate(AIArt $aiArt) {
        if (!auth()->user()->isModerator()) {
            return redirect()->route('map');
        }
        return view('ai-arts.moderate', ['aiArt' => $aiArt->load('user')]);
    }

    public function aiApprove(AIArt $aiArt) {
        if (!auth()->user()->isModerator()) {
            return redirect()->route('map');
        }

        // [15] Инструкция меняет только request_status и не проверяет состояние
        // работы. По прямому URL можно «одобрить» черновик без картинки или
        // работу, которую не размещали на карте. Проверяем инвариант здесь,
        // а в идеале — вынести переходы состояний в метод модели/сервис
        // (например, $aiArt->approve()) с валидацией допустимых статусов.
        // [15a] Инструкция возвращает на /moderation без ?tab=ai, поэтому после
        // решения модератор попадает на вкладку заявок и теряет контекст.
        // Возвращаем на AI-вкладку; ещё лучше — back() с сохранением фильтров.
        if ($aiArt->status !== AIArt::STATUS_READY || !$aiArt->is_placed) {
            return redirect()->route('moderation', ['tab' => 'ai'])
                ->with('error', 'Одобрить можно только готовую работу, размещённую на карте');
        }

        $aiArt->update(['request_status' => AIArt::REQUEST_APPROVED]);
        return redirect()->route('moderation', ['tab' => 'ai'])->with('success', 'AI-арт одобрен');
    }

    public function aiReject(AIArt $aiArt) {
        if (!auth()->user()->isModerator()) {
            return redirect()->route('map');
        }

        // Та же проверка состояния, что и в aiApprove (см. [15]).
        if ($aiArt->status !== AIArt::STATUS_READY || !$aiArt->is_placed) {
            return redirect()->route('moderation', ['tab' => 'ai'])
                ->with('error', 'Отклонить можно только готовую работу, размещённую на карте');
        }

        $aiArt->update(['request_status' => AIArt::REQUEST_REJECTED]);
        return redirect()->route('moderation', ['tab' => 'ai'])->with('success', 'AI-арт отклонён');
    }
}
