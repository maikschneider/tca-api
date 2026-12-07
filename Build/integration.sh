#!/usr/bin/env bash
#
# Rebuilds the throwaway "integration" branch: main plus every open pull request
# against main labelled "integration", merged in PR-number order. Conflicting PRs are skipped.
# PRs from forks are never merged, so their code never runs with a write token.
#
# Usage: Build/integration.sh [--push]
# Without --push the result is left as a detached HEAD for local inspection.
#
set -euo pipefail

label=${INTEGRATION_LABEL:-integration}
branch=${INTEGRATION_BRANCH:-integration}
remote=${INTEGRATION_REMOTE:-origin}
summary=${GITHUB_STEP_SUMMARY:-/dev/stdout}
output=${GITHUB_OUTPUT:-/dev/null}
push=false
if [[ ${1:-} == --push ]]; then
    push=true
fi

git fetch --quiet "$remote" main
git checkout --quiet --detach "$remote/main"
base=$(git rev-parse HEAD)

# Filtered here: `gh pr list --label` queries the search index, which lags behind label events.
prs=$(
    gh pr list --state open --base main --limit 200 \
        --json number,isCrossRepository,title,labels \
        --jq "map(select(any(.labels[]; .name == \"$label\"))) | sort_by(.number)[] | [.number, .isCrossRepository, .title] | @tsv"
)

merged=()
skipped=()
while IFS=$'\t' read -r number fork title; do
    if [[ -z $number ]]; then
        continue
    fi
    if [[ $fork == true ]]; then
        skipped+=("#$number $title: from a fork, not merged")
        continue
    fi
    git fetch --quiet "$remote" "refs/pull/$number/head"
    head=$(git rev-parse FETCH_HEAD)
    if git merge --quiet --no-ff -m "integration: #$number $title" "$head" >/dev/null 2>&1; then
        merged+=("#$number $title (\`${head:0:7}\`)")
    else
        conflicts=$(git diff --name-only --diff-filter=U | paste -sd, - | sed 's/,/, /g')
        git merge --abort
        skipped+=("#$number $title (\`${head:0:7}\`): conflicts in ${conflicts:-unknown files}")
    fi
done <<<"$prs"

result=$(git rev-parse HEAD)
pushed=false
if [[ $push == true ]]; then
    old=$(git ls-remote "$remote" "refs/heads/$branch" | cut -f1)
    if [[ -n $old ]] && git fetch --quiet "$remote" "$old" && [[ $(git rev-parse "$old^{tree}") == $(git rev-parse "HEAD^{tree}") ]]; then
        echo "Content of $branch is unchanged, not pushing."
    else
        git push --quiet --force-with-lease="refs/heads/$branch:$old" "$remote" "HEAD:refs/heads/$branch"
        pushed=true
    fi
fi

{
    echo "## \`$branch\` @ \`${result:0:7}\`"
    echo
    echo "Base: main @ \`${base:0:7}\`, pushed: $pushed"
    echo
    echo "### Merged"
    if ((${#merged[@]})); then printf -- '- %s\n' "${merged[@]}"; else echo "- none"; fi
    echo
    echo "### Skipped"
    if ((${#skipped[@]})); then printf -- '- %s\n' "${skipped[@]}"; else echo "- none"; fi
} >>"$summary"

{
    echo "sha=$result"
    echo "pushed=$pushed"
} >>"$output"
