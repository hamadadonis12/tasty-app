{{/* Names and labels shared by every TastyLife object. */}}

{{- define "tastylife.fullname" -}}
{{- if contains "tastylife" .Release.Name -}}
{{- .Release.Name | trunc 40 | trimSuffix "-" -}}
{{- else -}}
{{- printf "%s-tastylife" .Release.Name | trunc 40 | trimSuffix "-" -}}
{{- end -}}
{{- end -}}

{{- define "tastylife.labels" -}}
app.kubernetes.io/name: tastylife
app.kubernetes.io/instance: {{ .Release.Name }}
app.kubernetes.io/version: {{ .Values.image.tag | default .Chart.AppVersion | quote }}
app.kubernetes.io/managed-by: {{ .Release.Service }}
helm.sh/chart: {{ printf "%s-%s" .Chart.Name .Chart.Version }}
{{- end -}}

{{/* Selector labels for one component: (dict "root" $ "component" "api") */}}
{{- define "tastylife.selector" -}}
app.kubernetes.io/name: tastylife
app.kubernetes.io/instance: {{ .root.Release.Name }}
app.kubernetes.io/component: {{ .component }}
{{- end -}}

{{/* An image reference: (dict "root" $ "name" "tastylife-api") */}}
{{- define "tastylife.image" -}}
{{- $tag := required "image.tag is required (the release to run, e.g. v1.4.0)" .root.Values.image.tag -}}
{{- printf "%s/%s:%s" .root.Values.image.registry .name $tag -}}
{{- end -}}

{{/* The settings every API-based container reads. */}}
{{- define "tastylife.apiEnv" -}}
envFrom:
  - configMapRef:
      name: {{ include "tastylife.fullname" . }}-config
  - secretRef:
      name: {{ required "secrets.existingSecret is required" .Values.secrets.existingSecret }}
env:
  - name: APP_VERSION
    value: {{ .Values.image.tag | quote }}
  - name: APP_URL
    value: {{ printf "https://%s" .Values.hosts.api | quote }}
  - name: OWNER_PORTAL_URL
    value: {{ printf "https://%s" .Values.hosts.restaurant | quote }}
  - name: ADMIN_PORTAL_URL
    value: {{ printf "https://%s" .Values.hosts.admin | quote }}
  - name: REVERB_HOST
    value: {{ include "tastylife.fullname" . }}-reverb
  - name: SENTRY_ENVIRONMENT
    value: {{ .Values.config.APP_ENV | quote }}
{{- end -}}

{{- define "tastylife.containerSecurity" -}}
securityContext:
  allowPrivilegeEscalation: {{ .Values.podSecurity.allowPrivilegeEscalation }}
  readOnlyRootFilesystem: {{ .Values.podSecurity.readOnlyRootFilesystem }}
  capabilities:
    drop: [ALL]
{{- end -}}

{{/* Pod-level security for an image running as the given numeric user. */}}
{{- define "tastylife.podSecurity" -}}
securityContext:
  runAsNonRoot: true
  runAsUser: {{ . }}
  runAsGroup: {{ . }}
  fsGroup: {{ . }}
  seccompProfile:
    type: RuntimeDefault
{{- end -}}

{{- define "tastylife.pullSecrets" -}}
{{- with .Values.image.pullSecrets }}
imagePullSecrets:
{{- range . }}
  - name: {{ . }}
{{- end }}
{{- end }}
{{- end -}}
