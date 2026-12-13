<?php

namespace App\Http\Controllers\Admin;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;

use App\Models\Poll;
use App\Models\PollOption;

use App\Http\Controllers\Controller;

use Illuminate\Support\Facades\Redirect;
use Illuminate\Http\Request;

class PollsController extends Controller
{
    /**
     * Show Polls Index Page
     * @return View
     */
    public function index()
    {
        return view('admin.polls.index')
            ->withPolls(
                // Open polls first, then newest first
                Poll::orderByRaw('CASE WHEN `end` IS NOT NULL AND `end` != ? AND `end` <= ? THEN 1 ELSE 0 END', ['0000-00-00 00:00:00', date("Y-m-d H:i:s")])
                    ->orderBy('created_at', 'desc')
                    ->orderBy('id', 'desc')
                    ->paginate(10)
            )
        ;
    }

    /**
     * Show Poll Page
     * @param  Poll  $poll
     * @return View
     */
    public function show(Poll $poll)
    {
        $poll->load('options.user', 'options.votes.user');
        $poll->sortOptions();

        // One row per voter, newest vote first, listing every option they picked.
        $voters = $poll->options
            ->flatMap(fn ($option) => $option->votes->map(fn ($vote) => ['vote' => $vote, 'option' => $option]))
            ->groupBy(fn ($row) => $row['vote']->user_id)
            ->map(fn ($rows) => [
                'user'    => $rows->first()['vote']->user,
                'options' => $rows->sortByDesc(fn ($row) => $row['vote']->created_at)->pluck('option'),
                'voted'   => $rows->max(fn ($row) => $row['vote']->created_at),
            ])
            ->sortByDesc('voted')
            ->values();

        return view('admin.polls.show')
            ->withPoll($poll)
            ->withVoters($voters);
    }

    public function update(Poll $poll, Request $request)
    {
        $rules = [
            'name'          => 'filled',
            'status'        => 'in:draft,preview,published',
            'end'           => 'nullable|date',
        ];
        $messages = [
            'name.filled'           => 'Name cannot be empty',
            'status.in'             => 'Status must be draft, preview or published',
            'end.date'              => 'End must be a date',
        ];
        if (isset($request->event_id) && $request->event_id != 0) {
            $rules['event_id'] = 'exists:events,id';
            $messages['event_id'] = 'Event does not exist';
        }
        $this->validate($request, $rules, $messages);
        $poll->name = $request->name;
        $poll->status = $request->status;
        $poll->description = $request->description;
        $poll->event_id = null;
        if (isset($request->event_id) && $request->event_id != 0) {
            $poll->event_id = $request->event_id;
        }
        // An empty end date reopens the poll
        if ($request->has('end')) {
            $poll->end = $this->parseEnd($request->end);
        }
        if (!$poll->save()) {
            Session::flash('alert-danger', 'Cannot update Poll!');
            return Redirect::to('/admin/polls/' . $poll->slug);
        }
        Session::flash('alert-success', 'Successfully updated Poll!');
        return Redirect::to('/admin/polls/' . $poll->slug);
    }

    /**
     * Add Poll to Database
     * @param  Request $request
     * @return Redirect
     */
    public function store(Request $request)
    {
        $rules = [
            'name'          => 'required',
            'options'       => 'filled|array',
            'end'           => 'nullable|date',
        ];
        $messages = [
            'name.required'         => 'Name is required',
            'options.filled'        => 'Options cannot be empty',
            'options.array'         => 'Options must be an array',
            'end.date'              => 'End must be a date',
        ];
        if (isset($request->event_id) && $request->event_id != 0) {
            $rules['event_id'] = 'exists:events,id';
            $messages['event_id'] = 'Event does not exist';
        }
        $this->validate($request, $rules, $messages);
        $poll = new Poll();
        $poll->name = $request->name;
        $poll->user_id = Auth::id();
        $poll->event_id = null;
        if (isset($request->event_id) && $request->event_id != 0) {
            $poll->event_id = $request->event_id;
        }
        $poll->description = $request->description;
        $poll->allow_options_multi = ($request->allow_options_multi ? true : false);
        $poll->allow_options_user = ($request->allow_options_user ? true : false);
        $poll->end = $this->parseEnd($request->end);
        if (!$poll->save()) {
            Session::flash('alert-danger', 'Cannot create Poll!');
            return Redirect::back();
        }
        if (isset($request->options)) {
            foreach ($request->options as $option) {
                if (!$poll->addOption($option)) {
                    $poll->delete();
                    Session::flash('alert-danger', 'Cannot create Poll!');
                    return Redirect::back();
                }
            }
        }
        Session::flash('alert-success', 'Successfully created Poll!');
        return Redirect::to('/admin/polls/' . $poll->slug);
    }

    /**
     * Delete from the to Database
     * @param  Poll $poll
     * @return Redirect
     */
    public function destroy(Poll $poll)
    {
        if (!$poll->delete()) {
            Session::flash('alert-danger', 'Cannot delete Poll!');
            return Redirect::back();
        }
        Session::flash('alert-success', 'Successfully deleted Poll!');
        return Redirect::to('/admin/polls/');
    }

    /**
     * Add Poll Option to the Database
     * @param  Poll $poll
     * @param  Request $request
     * @return Redirect
     */
    public function storeOption(Poll $poll, Request $request)
    {
        if ($poll->hasEnded()) {
            Session::flash('alert-danger', 'Poll has ended');
            return Redirect::back();
        }
        $rules = [
            'options'       => 'filled|array',
        ];
        $messages = [
            'options.filled'        => 'Options cannot be empty',
            'options.array'         => 'Options must be an array',
        ];
        $this->validate($request, $rules, $messages);
        foreach ($request->options as $option) {
            if (!$poll->addOption($option)) {
                Session::flash('alert-danger', 'Cannot create Option!');
                return Redirect::back();
            }
        }
        Session::flash('alert-success', 'Successfully created Option!');
        return Redirect::to('/admin/polls/' . $poll->slug);
    }

    /**
     * Delete Poll Option from the the Database
     * @param  Poll $poll
     * @param  PollOption $option
     * @return Redirect
     */
    public function destroyOption(Poll $poll, PollOption $option)
    {
        if (!$option->delete()) {
            Session::flash('alert-danger', 'Cannot delete Option!');
            return Redirect::to('/admin/polls/' . $poll->slug);
        }
        Session::flash('alert-success', 'Successfully deleted Option!');
        return Redirect::to('/admin/polls/' . $poll->slug);
    }

    /**
     * End a Poll
     * @param  Poll $poll
     * @param  Request $request
     * @return Redirect
     */
    public function endPoll(Poll $poll, Request $request)
    {
        if (!$poll->endPoll()) {
            Session::flash('alert-danger', 'Cannot end Poll!');
            return Redirect::to('/admin/polls/' . $poll->slug);
        }
        Session::flash('alert-success', 'Successfully ended Poll!');
        return Redirect::to('/admin/polls/' . $poll->slug);
    }

    /**
     * Turn the end date from the form (datetime-local) into a database date
     * @param  string|null $end
     * @return string|null
     */
    private function parseEnd($end)
    {
        if (empty($end)) {
            return null;
        }
        return date('Y-m-d H:i:s', strtotime($end));
    }
}
