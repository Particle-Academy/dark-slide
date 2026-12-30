<?php

declare(strict_types=1);

namespace DarkSlide\Reader;

use SimpleXMLElement;

/**
 * A slide's transition and entrance animations, read back into the deck's words.
 *
 * Only what means the same thing in both places is returned. The deck knows
 * three transitions and four entrances; PowerPoint knows dozens, and one that
 * has no equivalent is left out rather than replaced by a neighbour. An effect
 * is recognised by what it DOES (the behaviours in the tree), not by its preset
 * number, because the same number is written with different contents.
 *
 * Left out, each at the place it is decided: a transition of another kind
 * ({@see transition()}), an effect with no equivalent ({@see effect()}), and a
 * shape whose builds do not add up to one entrance ({@see kept()}).
 *
 * @internal
 *
 * @phpstan-type Build array{spid: string|null, paragraph: int|null, entrance: bool, effect: string|null, direction: string|null, duration: int|null, trigger: string|null, delay: int, begin: int, step: int}
 */
final class SlideMotion
{
    private const NS_P = 'http://schemas.openxmlformats.org/presentationml/2006/main';

    private const NS_MC = 'http://schemas.openxmlformats.org/markup-compatibility/2006';

    private const NS_P14 = 'http://schemas.microsoft.com/office/powerpoint/2010/main';

    /** A time in the file is a 32-bit count of milliseconds. */
    private const MAX_MS = 2147483647;

    /**
     * The slide's own transition, or null.
     *
     * The file holds one per slide and nothing else, so a deck-wide
     * `theme.defaultTransition` comes back as the same transition stated on
     * every slide that used it.
     *
     * `duration` is PowerPoint's exact one where the file has it. Otherwise only
     * the speed step is there: slow reads as 700 and fast as 250, the values
     * that write the same step again, and medium, which is what no duration
     * writes, as none.
     *
     * @return array{kind: string, direction?: string, duration?: int}|null
     */
    public static function transition(SimpleXMLElement $slide): ?array
    {
        $node = self::slidePart($slide, 'transition');
        if ($node === null) {
            return null;
        }
        $out = null;
        foreach ($node->children(self::NS_P) as $child) {
            $out = match ($child->getName()) {
                // "Fade through black" is another transition under the same name.
                'fade' => self::isOn(self::attr($child, 'thruBlk')) ? null : ['kind' => 'fade'],
                'push' => self::push(self::attr($child, 'dir')),
                'circle' => ['kind' => 'zoom'],
                default => null,
            };
            if ($child->getName() !== 'sndAc' && $child->getName() !== 'extLst') {
                break;
            }
        }
        if ($out === null) {
            return null;
        }

        $duration = self::milliseconds((string) ($node->attributes(self::NS_P14)['dur'] ?? ''))
            ?? match (self::attr($node, 'spd')) {
                'slow' => 700,
                'med' => null,
                default => 250, // the format's default is fast
            };

        return $duration === null ? $out : $out + ['duration' => $duration];
    }

    /** @return array{kind: string, direction: string}|null */
    private static function push(string $dir): ?array
    {
        // It names the way the slide moves; left and right are where it comes from.
        $direction = ['' => 'right', 'l' => 'right', 'r' => 'left', 'u' => 'up', 'd' => 'down'][$dir] ?? null;

        return $direction === null ? null : ['kind' => 'slide', 'direction' => $direction];
    }

    /**
     * The entrance animation of each element, by its place in `$shapes`.
     *
     * @param  list<array{spid: string, paragraphs: int|null}>  $shapes  the slide's elements in order; `paragraphs` is null for anything but text
     * @param  int  $maxDepth  levels searched below a click; PowerPoint puts an effect on the second
     * @return array<int, array<string, mixed>>
     */
    public static function animations(SimpleXMLElement $slide, array $shapes, int $maxDepth): array
    {
        $builds = self::builds($slide, $maxDepth);
        if ($builds === []) {
            return [];
        }
        $kept = self::kept($builds, $shapes);

        // `order` is stated only when the slide plays its elements in another
        // order than it draws them; otherwise the drawing order says it.
        $played = array_keys($kept);
        $drawn = $played;
        sort($drawn);
        $out = [];
        foreach ($played as $n => $index) {
            [$first, $byParagraph] = $kept[$index];
            $animation = ['effect' => $first['effect'], 'trigger' => $first['trigger']];
            if ($first['direction'] !== null) {
                $animation['direction'] = $first['direction'];
            }
            $animation['duration'] = $first['duration'];
            if ($first['delay'] > 0) {
                $animation['delay'] = $first['delay'];
            }
            if ($played !== $drawn) {
                $animation['order'] = $n + 1;
            }
            if ($byParagraph) {
                $animation['byParagraph'] = true;
            }
            $out[$index] = $animation;
        }

        return $out;
    }

    /**
     * The elements whose builds add up to one entrance the deck can state, in
     * the order they play: the build that starts each, and whether it goes
     * paragraph by paragraph.
     *
     * One whole-shape entrance qualifies, whatever is done to the shape after
     * it. So does one entrance per paragraph, all alike, each later one on its
     * own click, which is exactly what `byParagraph` writes. Anything else has
     * no words here.
     *
     * @param  list<Build>  $builds
     * @param  list<array{spid: string, paragraphs: int|null}>  $shapes
     * @return array<int, array{Build, bool}>
     */
    private static function kept(array $builds, array $shapes): array
    {
        $indexOf = [];
        foreach ($shapes as $index => $shape) {
            if ($shape['spid'] !== '') {
                $indexOf[$shape['spid']] ??= $index;
            }
        }
        $bySpid = [];
        foreach ($builds as $at => $build) {
            if ($build['spid'] !== null && isset($indexOf[$build['spid']])) {
                $bySpid[$build['spid']][] = $at;
            }
        }

        $kept = [];
        $byFirst = [];
        foreach ($bySpid as $spid => $ats) {
            $index = $indexOf[$spid];
            $first = $builds[$ats[0]];
            $entrances = array_values(array_filter($ats, static fn (int $at): bool => $builds[$at]['entrance']));
            if ($first['effect'] === null || $first['trigger'] === null) {
                continue;
            }
            if ($first['paragraph'] === null) {
                if (count($entrances) === 1) {
                    $byFirst[$ats[0]] = [$index, false];
                }
            } elseif ($entrances === $ats && self::isParagraphBuild($builds, $ats, $shapes[$index]['paragraphs'])) {
                $byFirst[$ats[0]] = [$index, true];
            }
        }
        ksort($byFirst);

        // A follower whose click was left out still waits for that click, so it
        // takes the click over, with the time it had already been given.
        $clicked = [];
        foreach ($byFirst as $at => [$index, $byParagraph]) {
            $build = $builds[$at];
            $step = $build['step'];
            $lead = $builds[self::leadOf($builds, $at)];
            if ($build['trigger'] !== 'on-click' && $lead['trigger'] === 'on-click' && ! isset($clicked[$step])
                && ! isset($byFirst[self::leadOf($builds, $at)]) && ! self::continues($byFirst, $builds, self::leadOf($builds, $at), $shapes)) {
                if ($byParagraph && $build['begin'] !== $build['delay']) {
                    continue;
                }
                $build['trigger'] = 'on-click';
                $build['delay'] = $build['begin'];
            }
            $clicked[$step] = true;
            $kept[$index] = [$build, $byParagraph];
        }

        return $kept;
    }

    /**
     * Where the click a build belongs to starts.
     *
     * @param  list<Build>  $builds
     */
    private static function leadOf(array $builds, int $at): int
    {
        while ($at > 0 && $builds[$at - 1]['step'] === $builds[$at]['step']) {
            $at--;
        }

        return $at;
    }

    /**
     * Whether a build is a later paragraph of an element that was kept, so its
     * click is written even though it does not start the element.
     *
     * @param  array<int, array{int, bool}>  $byFirst
     * @param  list<Build>  $builds
     * @param  list<array{spid: string, paragraphs: int|null}>  $shapes
     */
    private static function continues(array $byFirst, array $builds, int $at, array $shapes): bool
    {
        $paragraph = $builds[$at]['paragraph'];

        return $paragraph !== null && isset($byFirst[$at - $paragraph]) && $byFirst[$at - $paragraph][1]
            && $shapes[$byFirst[$at - $paragraph][0]]['spid'] === $builds[$at]['spid'];
    }

    /**
     * @param  list<Build>  $builds
     * @param  list<int>  $ats
     */
    private static function isParagraphBuild(array $builds, array $ats, ?int $paragraphs): bool
    {
        if (count($ats) !== $paragraphs) {
            return false;
        }
        $first = $builds[$ats[0]];
        foreach ($ats as $n => $at) {
            $build = $builds[$at];
            if ($at !== $ats[0] + $n || $build['paragraph'] !== $n) {
                return false;
            }
            foreach (['effect', 'direction', 'duration', 'delay'] as $key) {
                if ($build[$key] !== $first[$key]) {
                    return false;
                }
            }
            if ($n > 0 && $build['trigger'] !== 'on-click') {
                return false;
            }
        }

        return true;
    }

    /**
     * Every build in the slide's main sequence, in the order they play.
     *
     * @return list<Build>
     */
    private static function builds(SimpleXMLElement $slide, int $maxDepth): array
    {
        $timing = self::slidePart($slide, 'timing');
        $root = self::child(self::child(self::child($timing, 'tnLst'), 'par'), 'cTn');
        $main = null;
        foreach (self::child($root, 'childTnLst')?->children(self::NS_P) ?? [] as $seq) {
            $timeNode = $seq->getName() === 'seq' ? self::child($seq, 'cTn') : null;
            if ($timeNode !== null && self::attr($timeNode, 'nodeType') === 'mainSeq') {
                $main = $timeNode;
                break;
            }
        }

        $builds = [];
        $step = 0;
        foreach (self::child($main, 'childTnLst')?->children(self::NS_P) ?? [] as $click) {
            $effects = [];
            foreach (self::child(self::child($click, 'cTn'), 'childTnLst')?->children(self::NS_P) ?? [] as $par) {
                self::effectNodes($par, 0, $maxDepth, $effects);
            }
            $lead = null;
            foreach ($effects as [$timeNode, $wait, $own]) {
                $build = self::effect($timeNode);
                $begin = $wait + ($own ?? 0);
                [$trigger, $delay] = self::trigger(self::attr($timeNode, 'nodeType'), $lead, $begin, $own ?? 0);
                $build += ['trigger' => $own === null ? null : $trigger, 'delay' => $delay, 'begin' => $begin, 'step' => $step];
                $lead ??= $build;
                $builds[] = $build;
            }
            $step++;
        }

        return $builds;
    }

    /**
     * The effect nodes below one click, each with how long the nodes around it
     * wait and how long it waits itself (null when it waits for something else).
     * PowerPoint puts a level between the click and the effect; this package
     * does not.
     *
     * @param  list<array{SimpleXMLElement, int, int|null}>  $found
     */
    private static function effectNodes(SimpleXMLElement $par, int $wait, int $levels, array &$found): void
    {
        $timeNode = $levels > 0 && $par->getName() === 'par' ? self::child($par, 'cTn') : null;
        if ($timeNode === null) {
            return;
        }
        $condition = self::child(self::child($timeNode, 'stCondLst'), 'cond');
        $own = $condition === null ? 0 : (self::attr($condition, 'evt') === '' ? self::milliseconds(self::attr($condition, 'delay') ?: '0') : null);
        if (self::attr($timeNode, 'presetClass') !== '') {
            $found[] = [$timeNode, $wait, $own];

            return;
        }
        foreach (self::child($timeNode, 'childTnLst')?->children(self::NS_P) ?? [] as $child) {
            self::effectNodes($child, min(self::MAX_MS, $wait + ($own ?? 0)), $levels - 1, $found);
        }
    }

    /**
     * When a build starts, relative to the one before it. PowerPoint names it;
     * this package writes only the time, counted from the build that has the
     * click: from the lead's end on is `after-prev`, before that `with-prev`.
     *
     * @param  Build|null  $lead
     * @return array{string|null, int}
     */
    private static function trigger(string $nodeType, ?array $lead, int $begin, int $own): array
    {
        if ($nodeType !== '') {
            return [['clickEffect' => 'on-click', 'withEffect' => 'with-prev', 'afterEffect' => 'after-prev'][$nodeType] ?? null, $own];
        }
        if ($lead === null) {
            return ['on-click', $begin];
        }
        $since = $begin - $lead['begin'];
        if ($lead['duration'] !== null && $since >= $lead['duration']) {
            return ['after-prev', $since - $lead['duration']];
        }

        return $since >= 0 ? ['with-prev', $since] : [null, 0];
    }

    /**
     * What one effect node does and to what. `effect` is null when the deck has
     * no word for it: another class of effect, a repeating or reversing one, one
     * that runs letter by letter, or one whose parts are not exactly the parts
     * of a fade, a fly-in, a wipe or a zoom over one duration.
     *
     * @return array{spid: string|null, paragraph: int|null, entrance: bool, effect: string|null, direction: string|null, duration: int|null}
     */
    private static function effect(SimpleXMLElement $timeNode): array
    {
        $plain = self::child($timeNode, 'iterate') === null
            && in_array(self::attr($timeNode, 'repeatCount'), ['', '1000'], true)
            && self::attr($timeNode, 'repeatDur') === ''
            && ! self::isOn(self::attr($timeNode, 'autoRev'));
        $target = null;
        $durations = [];
        $filters = [];
        $moves = [];
        $scales = 0;
        foreach (self::child($timeNode, 'childTnLst')?->children(self::NS_P) ?? [] as $behaviour) {
            $common = self::child($behaviour, 'cBhvr');
            $kind = $behaviour->getName();
            $attribute = (string) (self::child(self::child($common, 'attrNameLst'), 'attrName') ?? '');
            $of = self::target($common);
            $target ??= $of;
            $plain = $plain && $of !== null && $of === $target;
            if ($kind === 'set') {
                $plain = $plain && $attribute === 'style.visibility'
                    && self::attr(self::child(self::child($behaviour, 'to'), 'strVal'), 'val') === 'visible';

                continue;
            }
            $durations[] = self::milliseconds(self::attr(self::child($common, 'cTn'), 'dur')) ?? 0;
            if ($kind === 'animEffect' && self::attr($behaviour, 'transition') === 'in') {
                $filters[] = self::attr($behaviour, 'filter');
            } elseif ($kind === 'anim' && $attribute !== '' && ! isset($moves[$attribute])) {
                $moves[$attribute] = self::fromTo($behaviour);
            } elseif ($kind === 'animScale' && self::isGrowth($behaviour)) {
                $scales++;
            } else {
                $plain = false;
            }
        }

        $entrance = self::attr($timeNode, 'presetClass') === 'entr';
        $duration = $durations !== [] && count(array_unique($durations)) === 1 && $durations[0] > 0 ? $durations[0] : null;
        [$effect, $direction] = $plain && $entrance && $duration !== null
            ? self::name($filters, $moves, $scales)
            : [null, null];

        return [
            'spid' => $target['spid'] ?? null,
            'paragraph' => $target['paragraph'] ?? null,
            'entrance' => $entrance,
            'effect' => $effect,
            'direction' => $direction,
            'duration' => $duration,
        ];
    }

    /**
     * @param  list<string>  $filters
     * @param  array<string, array{string, string}|null>  $moves
     * @return array{string|null, string|null}
     */
    private static function name(array $filters, array $moves, int $scales): array
    {
        if ($filters === ['fade']) {
            $grows = $scales === 1 && $moves === [];
            if ($scales === 0 && count($moves) === 2
                && ($moves['ppt_w'] ?? null) === ['0', '#ppt_w'] && ($moves['ppt_h'] ?? null) === ['0', '#ppt_h']) {
                $grows = true;
            }

            return $grows ? ['zoom', null] : ($scales === 0 && $moves === [] ? ['fade', null] : [null, null]);
        }
        if ($scales > 0) {
            return [null, null];
        }
        if ($filters !== []) {
            // The filter names the edge the wipe starts from; up is from the bottom.
            $direction = $moves === [] && count($filters) === 1
                ? ['wipe(left)' => 'left', 'wipe(right)' => 'right', 'wipe(down)' => 'up', 'wipe(up)' => 'down'][$filters[0]] ?? null
                : null;

            return $direction === null ? [null, null] : ['wipe', $direction];
        }

        // PowerPoint states both axes and holds one still. A move on both is a
        // fly-in from a corner, which the deck has no word for.
        $moving = [];
        foreach ($moves as $attribute => $move) {
            if ($move !== ['#' . $attribute, '#' . $attribute]) {
                $moving[$attribute] = $move;
            }
        }
        $direction = match ($moving) {
            ['ppt_x' => ['0-#ppt_w/2', '#ppt_x']] => 'left',
            ['ppt_x' => ['1+#ppt_w/2', '#ppt_x']] => 'right',
            ['ppt_y' => ['1+#ppt_h/2', '#ppt_y']] => 'up',
            ['ppt_y' => ['0-#ppt_h/2', '#ppt_y']] => 'down',
            default => null,
        };

        return $direction === null ? [null, null] : ['fly-in', $direction];
    }

    /**
     * The two values an `<p:anim>` runs between, when it has exactly a start and
     * an end.
     *
     * @return array{string, string}|null
     */
    private static function fromTo(SimpleXMLElement $anim): ?array
    {
        $values = [];
        foreach (self::child($anim, 'tavLst')?->children(self::NS_P) ?? [] as $tav) {
            $val = self::child($tav, 'val');
            // LibreOffice leaves out the time of the start.
            $values[self::attr($tav, 'tm') ?: '0'] = self::attr(self::child($val, 'strVal') ?? self::child($val, 'fltVal'), 'val');
        }

        return count($values) === 2 && isset($values['0'], $values['100000']) ? [$values['0'], $values['100000']] : null;
    }

    /** Whether an `<p:animScale>` grows from nothing to full size. */
    private static function isGrowth(SimpleXMLElement $scale): bool
    {
        $from = self::child($scale, 'from');
        $to = self::child($scale, 'to');

        return self::attr($from, 'x') === '0' && self::attr($from, 'y') === '0'
            && self::attr($to, 'x') === '100000' && self::attr($to, 'y') === '100000'
            && self::child($scale, 'by') === null;
    }

    /**
     * What a behaviour acts on: a whole shape or one of its paragraphs. Null for
     * anything else (a slide, a sound, a part of a chart, a run of characters).
     *
     * @return array{spid: string, paragraph: int|null}|null
     */
    private static function target(?SimpleXMLElement $common): ?array
    {
        $shape = self::child(self::child($common, 'tgtEl'), 'spTgt');
        $spid = self::attr($shape, 'spid');
        if ($shape === null || $spid === '') {
            return null;
        }
        $parts = [];
        foreach ($shape->children(self::NS_P) as $part) {
            $parts[] = $part;
        }
        if ($parts === []) {
            return ['spid' => $spid, 'paragraph' => null];
        }
        $range = $parts[0]->getName() === 'txEl' ? self::child($parts[0], 'pRg') : null;
        $start = self::milliseconds(self::attr($range, 'st'));
        if ($start === null || self::attr($range, 'end') !== self::attr($range, 'st')) {
            return null;
        }

        return ['spid' => $spid, 'paragraph' => $start];
    }

    /**
     * The slide's `<p:transition>` or `<p:timing>`. PowerPoint wraps one it
     * wrote with newer features in an alternative; the first branch that has it
     * is the one meant, and a later one is a substitute for older programs.
     */
    private static function slidePart(SimpleXMLElement $slide, string $name): ?SimpleXMLElement
    {
        $direct = self::child($slide, $name);
        if ($direct !== null) {
            return $direct;
        }
        foreach ($slide->children(self::NS_MC) as $alternate) {
            if ($alternate->getName() !== 'AlternateContent') {
                continue;
            }
            foreach ($alternate->children(self::NS_MC) as $branch) {
                $found = self::child($branch, $name);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }

    private static function child(?SimpleXMLElement $node, string $name): ?SimpleXMLElement
    {
        foreach ($node?->children(self::NS_P) ?? [] as $child) {
            if ($child->getName() === $name) {
                return $child;
            }
        }

        return null;
    }

    private static function attr(?SimpleXMLElement $node, string $name): string
    {
        // attributes(), not $node[$name]: an element reached through children()
        // looks its attributes up in that namespace.
        return $node === null ? '' : (string) ($node->attributes()[$name] ?? '');
    }

    private static function isOn(string $value): bool
    {
        return $value === '1' || $value === 'true';
    }

    private static function milliseconds(string $value): ?int
    {
        return preg_match('/^[0-9]{1,10}$/D', $value) === 1 && (int) $value <= self::MAX_MS ? (int) $value : null;
    }
}
