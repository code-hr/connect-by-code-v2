# R08 interruption (sourced by korak-r08.sh): a first import killed with SIGKILL after its 90th new product,
# then the quarter-hour check finishes it in a new process.
sbx_wp eval-file "$DIR/r08/interrupt.php" kill >"$SBX/kill.log" 2>&1
echo "INFO  prekinuti proces: izlaz $? ($(grep -v Killed "$SBX/kill.log" | tr "\n" " " | cut -c1-200))"
step "$DIR/r08/interrupt.php" resume
