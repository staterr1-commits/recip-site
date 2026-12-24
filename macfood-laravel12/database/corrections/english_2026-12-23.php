<?php

/*
 * Reviewed English corrections (2026-12-23): obvious transcription (OCR) and
 * typesetting errors only, each one checked against the sense of the
 * sentence in the stored book text. No ingredient, quantity, unit,
 * temperature, time, serving or order of steps is touched. Doubtful cases
 * are not here; they are listed for manual review in the report.
 *
 * Applied by `php artisan content:english-corrections` as a new edition of
 * the record (the archived original is never changed and stays visible on
 * the page). Each entry: record id, part (title | ingredients | steps), the
 * exact text as it reads now, the corrected text, and why.
 */
return [
    [62853, 'title', 'Ground Rice Puodijvg', 'Ground Rice Pudding', 'OCR: “Puodijvg” for “Pudding”'],
    [62853, 'steps', 'hake it of a pale brown', 'bake it of a pale brown', 'OCR: “hake” for “bake”'],
    [62883, 'steps', 'where it will not boll.', 'where it will not boil.', 'OCR: “boll” for “boil”'],
    [55925, 'steps', 'pepper, caver, and cook', 'pepper, cover, and cook', 'OCR: “caver” for “cover”'],
    [63052, 'steps', 'Hake a mushroom sauce', 'Make a mushroom sauce', 'OCR: “Hake” for “Make”'],
    [65891, 'steps', 'Make a hatter of five eggs', 'Make a batter of five eggs', 'OCR: “hatter” for “batter”'],
    [61882, 'steps', 'make into bails;', 'make into balls;', 'OCR: “bails” for “balls”'],
    [55472, 'steps', 'try haricot beaus,', 'try haricot beans,', 'OCR: “beaus” for “beans”'],
    [55360, 'steps', 'and threw it into boiling water', 'and throw it into boiling water', 'OCR: “threw” for “throw”'],
    [55360, 'steps', 'drain it off and threw away the water', 'drain it off and throw away the water', 'OCR: “threw” for “throw”'],
    [62930, 'steps', 'take up the Iamb.', 'take up the lamb.', 'OCR: “Iamb” for “lamb”'],
    [62869, 'steps', 'careful not to bum.', 'careful not to burn.', 'OCR: “bum” for “burn”'],
    [64588, 'steps', 'in large Quantitles,', 'in large Quantities,', 'OCR: “Quantitles” for “Quantities”'],
    [55243, 'steps', 'It it comes out clean', 'If it comes out clean', 'OCR: “It it” for “If it”'],
    [58432, 'steps', 'turn it into a a quart timbale mold', 'turn it into a quart timbale mold', 'repeated word “a”'],
    [59410, 'steps', 'stoned, and and chopped dates', 'stoned, and chopped dates', 'repeated word “and”'],
    [59726, 'steps', 'trying them with a a fork', 'trying them with a fork', 'repeated word “a”'],
    [59804, 'steps', 'reaching nearly to the the rim', 'reaching nearly to the rim', 'repeated word “the”'],
    // Second review (2026-12-23), each confirmed by the source itself:
    [63110, 'steps', 'slit about halt an inch long', 'slit about half an inch long', 'OCR: “halt” for “half” (the book writes “half an inch” 15 times; “halt” occurs only here)'],
    [55472, 'steps', 'one or two beads of garlic', 'one or two heads of garlic', 'OCR: “beads” for “heads” (the book writes “head of garlic” and “heads of garlic” elsewhere)'],
    [2980, 'steps', 'Hat it with cream and sugar', 'Eat it with cream and sugar', 'OCR: “Hat” for “Eat” (the book ends four other recipes with “Eat it with”)'],
    [141, 'title', 'Breakfast Bolls', 'Breakfast Rolls', 'OCR: “Bolls” for “Rolls” (the recipe itself says “Make it into six rolls”)'],
];
