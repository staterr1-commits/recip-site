<label class="blk" for="t-title">Title</label>
<input id="t-title" type="text" name="title" maxlength="160" required value="{{ old('title', $theme?->title) }}">
<label class="blk" for="t-slug">Slug (address: /historical-recipes/themes/…)</label>
<input id="t-slug" type="text" name="slug" maxlength="120" required pattern="[a-z0-9]+(-[a-z0-9]+)*" value="{{ old('slug', $theme?->slug) }}">
<label class="blk" for="t-summary">Summary (one sentence, shown on cards)</label>
<input id="t-summary" type="text" name="summary" maxlength="300" value="{{ old('summary', $theme?->summary) }}">
<label class="blk" for="t-intro">Introduction (plain text)</label>
<textarea id="t-intro" name="intro" rows="5" maxlength="5000">{{ old('intro', $theme?->intro) }}</textarea>
<label class="blk" for="t-pos">Position</label>
<input id="t-pos" type="number" name="position" min="0" max="100000" value="{{ old('position', $theme?->position ?? 0) }}">
