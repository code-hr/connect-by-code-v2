# R10 interruption (sourced by korak-r10.sh): the photo queue killed with SIGKILL after its third
# attachment, then the queue's resumption in a new process.
step "$DIR/r10/interrupt.php" prepare
sbx_wp eval-file "$DIR/r10/interrupt.php" kill >"$SBX/kill.log" 2>&1
echo "INFO  prekinuti proces: izlaz $? ($(grep -v Killed "$SBX/kill.log" | tr "\n" " " | cut -c1-200))"
step "$DIR/r10/interrupt.php" resume
