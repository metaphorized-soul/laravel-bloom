# subset-bound-v1

The portable profile sizes a filter for n distinct typed values, requested rate p, m usable bits and k distinct positions. FilterDimensions::estimate(t) takes the number of distinct inputs supplied by the caller. It returns zero at t=0. Insertion attempts and observed positives are separate quantities.

## Finite probability model

Assume each item independently chooses a uniformly random k-subset. Given b occupied bits, a fresh probe succeeds with probability C(b,k)/C(m,k), zero for b<k. Evaluate as a product of k ratios (b-i)/(m-i) or sum their logs. For one item b=k, so the model gives exactly 1/C(m,k). Choose the first m from 2 through 128 whose central binomial coefficient meets the target with k=floor(m/2). That coefficient maximizes mask diversity at each m.

For t≥2 the expected marginal occupancy is q=1−(1−k/m)^t. The estimator uses q^k as a conservative upper bound in the ideal model. To see why, fix the k probe bits. In each insertion, conditioning on one specified bit being absent gives a uniform k-subset of the remaining bits. Couple by replacing that bit if selected with a random unused one. This can only increase coverage of other probe bits. Applying this independently to every insertion shows that coverage of one bit conditioned on all the others being covered is at most q. Multiply along the conditional chain. This argument needs independent uniform masks. It does not establish independence of hash outputs.

The exact unconditional probability averages C(b,k)/C(m,k) over the entire occupancy distribution. Substituting the mean b into this nonlinear function is generally wrong. A specific populated filter can exceed the requested rate. The historical conventional estimate (1−exp(−kt/m))^k ignores finite draws and is retained for comparison only.

## Sizing and limits

For n≥2 invert the bound for each k from 1 through 64. Use m=max(k+1,ceil(k/[1−(1−p^(1/k))^(1/n)])). Choose the smallest m, then lower k for ties. This adds roughly k/2 bits to the continuous inverse for fixed k at large n. No blanket percentage is added. Require ln(estimate) ≤ ln(p)+1e−12 for constructed dimensions. Use log1p and expm1 to protect small differences. Check finite range before casting. At extreme loads saturation to one or underflow to zero is possible. Counts above 2^53 may round together in the floating estimate.

Use 64-bit PHP. Both n and m are capped at 2^47−1. Validate 1≤k<m. Allocation is floor((m−1)/8)+1 bytes with trailing padding excluded from indexing. Sizing uses bounded computation and constant space without allocation proportional to capacity. Drivers must separately enforce memory budgets.

FilterOptions still accepts finite 0<p<1. This portable policy accepts 1e−9≤p<1 subject to size limits. The floor is an engineering support decision. Limit the target to roughly 30 bits of surprise (the tightest whole decimal decade within 30 bits), leaving over 34 bits of headroom relative to a single 64-bit output and keeping typical optimal k around 30 or less. Even one item at the floor has C(33,16)=1,166,803,110 potential masks. A full frame per ordinal avoids an explicit single-digest bottleneck, but related non-cryptographic hashes do not imply 64k independent bits. The floor is neither a theoretical cutoff nor an empirical certification. At 1e−9 even 100 expected hits need 100 billion probes. Lower targets such as 1e−30, 1e−50 and the smallest positive double fail explicitly. Native engines need their own policy.
