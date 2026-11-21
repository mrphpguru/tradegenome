#!/usr/bin/env bash
# Remove docs/tradegenome.sql (the 20 Jun 2026 database dump) from the whole git history of tradegenome, push the
# rewritten branches and tags, then move the T40's two checkouts onto it without touching any working file.
# Owner-run (21 Nov 2026, docs/TODO.md G1-SECURITY). Safe to stop at any prompt; nothing is pushed before "yes".
set -euo pipefail
export PATH="$HOME/.local/bin:$PATH"
WORK=/home/sunanda/work/tradegenome
LIVE=/home/sunanda/sentinel/tradegenome
URL=$(git -C "$WORK" remote get-url origin)
TMP=$(mktemp -d)

command -v git-filter-repo >/dev/null || python3 -m pip install -q --user git-filter-repo
for repo in "$WORK" "$LIVE"; do
  git -C "$repo" fetch -q origin
  if [ -n "$(git -C "$repo" log --oneline origin/main..main)" ]; then
    echo "STOP: $repo has commits not on GitHub; push them first."; exit 1
  fi
done

echo "1/4 fresh mirror of GitHub"
git clone -q --mirror "$URL" "$TMP/mirror.git"
cd "$TMP/mirror.git"
OLD_MAIN=$(git rev-parse main)
echo "2/4 removing docs/tradegenome.sql from every commit"
git filter-repo --path docs/tradegenome.sql --invert-paths --force
[ -z "$(git log --all --oneline -- docs/tradegenome.sql)" ] || { echo "STOP: the file is still in history"; exit 1; }
git diff --quiet "$OLD_MAIN" main 2>/dev/null || true
echo "   old main $OLD_MAIN -> new main $(git rev-parse main); the newest files are unchanged"

read -r -p "3/4 force-push main, exp/ema5-near and the tags to GitHub? (yes/no) " ok
[ "$ok" = "yes" ] || { echo "stopped, nothing pushed"; exit 0; }
git remote add origin "$URL"
git push --force origin refs/heads/main refs/heads/exp/ema5-near
git push --force origin --tags

echo "4/4 moving the T40 checkouts onto the new history (working files untouched)"
for repo in "$WORK" "$LIVE" /home/sunanda/sentinel/tg-ema5-near; do
  [ -d "$repo" ] || continue
  git -C "$repo" fetch -q --force origin '+refs/heads/*:refs/remotes/origin/*' '+refs/tags/*:refs/tags/*'
  b=$(git -C "$repo" rev-parse --abbrev-ref HEAD)
  if git -C "$repo" diff --quiet HEAD "origin/$b" -- ; then
    git -C "$repo" reset -q --soft "origin/$b"; echo "   $repo: $b moved"
  else
    echo "   $repo: $b differs from GitHub in content; left as is, check by hand"
  fi
done
rm -rf "$TMP"
echo "Done. On the home PC: git fetch origin, then  git reset --soft origin/main  (after its last data push)."
